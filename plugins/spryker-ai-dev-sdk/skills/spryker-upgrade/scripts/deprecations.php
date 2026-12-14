<?php

/**
 * The gate #3 deprecation table and the developer's decisions.
 *
 * Usage:
 *   php $UP/deprecations.php table                                    rows from plugin-usage-report.json -> deprecations.json, deprecation-table.md
 *   php $UP/deprecations.php decide <item> apply|defer|keep --reason <text>
 *   php $UP/deprecations.php check <item> passed|blocked --flow <page or flow> --evidence <text> [--reason <text>]
 *   php $UP/deprecations.php accept <item> --reason <text>
 *   php $UP/deprecations.php verify                                   each decision against the code
 *
 * check: the result of the check of the page or flow that exercises the stack of an applied item.
 * blocked (no data, no user, the page not reachable) needs --reason; the item is then
 * applied-unverified. accept records the developer's decision to keep an applied-unverified swap.
 * A new decision for an item drops its check and accept.
 * table: the replacement is the first class name of the `@deprecated` note. Flags per row:
 * "registered" (the replacement is already named in a file of the old item), "shared" (another
 * item names the same replacement), "interface" (the vendor files of both classes list different
 * interfaces). Decisions of an earlier run stay, and so do the hand-filled columns of
 * deprecation-table.md (Difference, Possible consequences, Recommendation). An item that left the
 * report (an applied swap) stays in the table while it has a decision.
 * verify: `apply` needs the full class name of the old item (a `use` line or `\\Fqcn`, not in a
 * comment) gone from its files; `defer` and `keep` need it still there; an item without a decision is
 * a problem; a usedIn file that is gone is a problem unless `decide … apply --removed <file>` recorded
 * it. Each item of plugin-usage-report.json must be in the table with the same usedIn files; the
 * content counts, not the file time, so a new run of check-plugin-usage.php with the same result
 * passes. An item without `usedIn` files (a project plugin to port) is listed as not checked.
 * An applied item also needs its check: none recorded is a problem; blocked is listed as
 * applied-unverified (not proven) and is a problem until the developer accepts it.
 * A class name in a string (`"Spryker\\...\\FooPlugin"`) counts as a use.
 * table refuses a report without either key or with an entry that lacks a field; decide refuses a
 * blank reason; verify without deprecations.json is exit 2.
 *
 * Exit codes: 0 ok, 1 verify found problems or an item has no decision, 2 usage error or no input.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

const DEP_FILE = 'deprecations.json';
const DEP_CHECK_RESULTS = ['passed', 'blocked'];

function dep_short(string $fqcn): string
{
    return ltrim(substr($fqcn, (int)strrpos('\\' . $fqcn, '\\')), '\\');
}

/** @return list<string> the interface short names of the vendor file of a class, or [] when not installed */
function dep_interfaces(string $root, string $fqcn): array
{
    $files = glob($root . '/vendor/*/*/src/' . str_replace('\\', '/', ltrim($fqcn, '\\')) . '.php') ?: [];
    if ($files === [] || !preg_match('/\bimplements\s+([^{]+)\{/', (string)file_get_contents($files[0]), $m)) {
        return [];
    }
    $names = array_map(static fn (string $n): string => dep_short(trim($n)), explode(',', $m[1]));
    sort($names);

    return $names;
}

function dep_load(string $stateDir, bool $rebuild = false): array
{
    $file = $stateDir . '/' . DEP_FILE;
    if (!is_file($file)) {
        return ['items' => []];
    }
    $data = json_decode((string)file_get_contents($file), true);
    $valid = is_array($data) && is_array($data['items'] ?? null);
    foreach ($valid ? $data['items'] : [] as $name => $item) {
        if (!is_string($name) || !is_array($item) || !is_array($item['usedIn'] ?? null)
            || !(($item['decision'] ?? null) === null || in_array($item['decision'], ['apply', 'defer', 'keep'], true))
            || !(($item['check'] ?? null) === null || (is_array($item['check']) && in_array($item['check']['result'] ?? null, DEP_CHECK_RESULTS, true)))) {
            $valid = false;
            break;
        }
    }
    if (!$valid && $rebuild) {
        fwrite(STDERR, DEP_FILE . " cannot be read; the table is built again without earlier decisions.\n");

        return ['items' => []];
    }
    if (!$valid) {
        fwrite(STDERR, DEP_FILE . " cannot be read (not JSON, or not {\"items\": {<item>: {\"usedIn\": [...], ...}}}); run deprecations.php table again.\n");
        exit(2);
    }

    return $data;
}

function dep_save(string $stateDir, array $data): void
{
    file_put_contents($stateDir . '/' . DEP_FILE, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

/**
 * Whether one of the files names the class: an import in any `use` form (single, aliased, group, a
 * namespace prefix), a full name, or a name resolved through them. Comments do not count.
 *
 * @param string|list<string> $code the code of each file
 */
function dep_names_class(string|array $code, string $fqcn): bool
{
    foreach ((array)$code as $file) {
        if (in_array(strtolower(ltrim($fqcn, '\\')), spryker_upgrade_class_refs((string)$file), true)) {
            return true;
        }
    }

    return false;
}

/**
 * The hand-filled columns (Difference, Possible consequences, Recommendation) of each item of an
 * existing deprecation-table.md, by item name.
 *
 * @return array<string, list<string>>
 */
function dep_hand_filled(string $file): array
{
    $filled = [];
    foreach (spryker_upgrade_md_rows($file) as $cells) {
        $hand = array_slice(array_pad($cells, 7, ''), 4, 3);
        if (implode('', $hand) !== '') {
            $filled[trim($cells[0], '` ')] = $hand;
        }
    }

    return $filled;
}

function dep_cell(string $text): string
{
    return str_replace('|', '\\|', $text);
}

function dep_text(string $root, string $file): string
{
    return is_file($root . '/' . $file) ? (string)file_get_contents($root . '/' . $file) : '';
}

/** The trimmed value after an option, or '' when the option is not given. */
function dep_option(array $argv, string $name): string
{
    $at = array_search($name, $argv, true);

    return $at === false ? '' : trim((string)($argv[$at + 1] ?? ''));
}

/**
 * The applied items whose page or flow check was blocked: item => the reason for the report's
 * `- not-proven:` line.
 *
 * @return array<string, string>
 */
function dep_unverified(array $data): array
{
    $unverified = [];
    foreach ((array)($data['items'] ?? []) as $name => $item) {
        $check = is_array($item) ? ($item['check'] ?? null) : null;
        if (($item['decision'] ?? null) === 'apply' && is_array($check) && ($check['result'] ?? null) === 'blocked') {
            $unverified[(string)$name] = 'plugin stack swapped, ' . ($check['flow'] ?? '') . ' not checked: ' . ($check['reason'] ?? '');
        }
    }

    return $unverified;
}

if (!(PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)) {
    return;
}

$mode = $argv[1] ?? '';
if ($mode === '--help' || $mode === '-h' || !in_array($mode, ['table', 'decide', 'check', 'accept', 'verify'], true)) {
    fwrite($mode === '--help' ? STDOUT : STDERR, "Usage: deprecations.php table | decide <item> apply|defer|keep --reason <text>\n"
        . "       | check <item> passed|blocked --flow <page or flow> --evidence <text> [--reason <text>] | accept <item> --reason <text> | verify\n");
    exit($mode === '--help' ? 0 : 2);
}
$root = spryker_upgrade_project_root();
if ($mode !== 'table' && !is_file(spryker_upgrade_state_path($root) . '/' . DEP_FILE)) {
    fwrite(STDERR, DEP_FILE . " not found. Run deprecations.php table first.\n");
    exit(2);
}
$stateDir = spryker_upgrade_state_dir($root);
$data = dep_load($stateDir, $mode === 'table');

if ($mode === 'table') {
    $report = is_file($stateDir . '/plugin-usage-report.json') ? json_decode((string)file_get_contents($stateDir . '/plugin-usage-report.json'), true) : null;
    if (!is_array($report)) {
        fwrite(STDERR, "plugin-usage-report.json not found. Run check-plugin-usage.php first.\n");
        exit(2);
    }
    if (!is_array($report['deprecated'] ?? null) && !is_array($report['projectPluginsNeedingPorting'] ?? null)) {
        fwrite(STDERR, "plugin-usage-report.json has neither \"deprecated\" nor \"projectPluginsNeedingPorting\". Run check-plugin-usage.php again.\n");
        exit(2);
    }
    foreach ((array)($report['deprecated'] ?? []) as $i => $d) {
        if (!is_string($d['plugin'] ?? null) || !is_array($d['usedIn'] ?? null) || !is_string($d['note'] ?? null)) {
            fwrite(STDERR, "plugin-usage-report.json: deprecated entry $i needs \"plugin\", \"usedIn\" (a list) and \"note\".\n");
            exit(2);
        }
    }
    foreach ((array)($report['projectPluginsNeedingPorting'] ?? []) as $i => $p) {
        if (!is_string($p['projectPlugin'] ?? null)) {
            fwrite(STDERR, "plugin-usage-report.json: projectPluginsNeedingPorting entry $i needs \"projectPlugin\".\n");
            exit(2);
        }
    }
    $items = [];
    foreach ((array)($report['deprecated'] ?? []) as $d) {
        $replacement = preg_match('/\\\\?[A-Z][A-Za-z0-9]*(?:\\\\[A-Z][A-Za-z0-9]*)+/', (string)$d['note'], $m) ? ltrim($m[0], '\\') : '';
        $items[$d['plugin']] = ['replacement' => $replacement, 'usedIn' => $d['usedIn'], 'note' => $d['note']];
    }
    foreach ((array)($report['projectPluginsNeedingPorting'] ?? []) as $p) {
        $items[$p['projectPlugin']] = ['replacement' => '', 'usedIn' => [], 'note' => (string)($p['reason'] ?? ''), 'porting' => true];
    }
    foreach ($data['items'] as $name => $earlier) {
        if (!isset($items[$name]) && ($earlier['decision'] ?? null) !== null) {
            $items[$name] = $earlier + ['replacement' => '', 'note' => ''];
        }
    }
    $handFilled = dep_hand_filled($stateDir . '/deprecation-table.md');
    $successors = array_count_values(array_filter(array_column($items, 'replacement')));
    $lines = ['| Item | Where it is used | Replacement | Flags | Difference | Possible consequences | Recommendation |', '|---|---|---|---|---|---|---|'];
    foreach ($items as $name => &$item) {
        $flags = [];
        $text = array_map(static fn (string $f): string => dep_text($root, $f), $item['usedIn']);
        if ($item['replacement'] !== '' && dep_names_class($text, $item['replacement'])) {
            $flags[] = 'registered';
        }
        if ($item['replacement'] !== '' && $successors[$item['replacement']] > 1) {
            $flags[] = 'shared';
        }
        if ($item['replacement'] !== '' && dep_interfaces($root, $name) !== dep_interfaces($root, $item['replacement'])) {
            $flags[] = 'interface';
        }
        $item['flags'] = $flags;
        $item['decision'] = $data['items'][$name]['decision'] ?? null;
        $item['reason'] = $data['items'][$name]['reason'] ?? null;
        foreach (['check', 'accepted'] as $kept) {
            if (isset($data['items'][$name][$kept])) {
                $item[$kept] = $data['items'][$name][$kept];
            }
        }
        $hand =array_map(static fn (string $cell): string => $cell === '' ? '' : ' ' . dep_cell($cell), $handFilled[$name] ?? ['', '', '']);
        $lines[] = '| `' . $name . '` | ' . implode(', ', $item['usedIn']) . ' | ' . ($item['replacement'] !== '' ? '`' . $item['replacement'] . '`' : 'none named')
            . ' | ' . implode(', ', $flags) . ' |' . implode(' |', $hand) . ' |';
    }
    unset($item);
    $data['items'] = $items;
    dep_save($stateDir, $data);
    file_put_contents($stateDir . '/deprecation-table.md', implode("\n", $lines) . "\n");
    echo 'Deprecation table: ' . count($items) . " item(s)\nFlags: registered = replacement already used, shared = one successor for several items, interface = different interfaces\n";
    echo 'Detail: ' . spryker_upgrade_rel($stateDir . '/deprecation-table.md', $root) . ' and ' . DEP_FILE . "\n";
    exit(0);
}

if ($mode === 'decide') {
    $item = $argv[2] ?? '';
    $decision = $argv[3] ?? '';
    $reasonAt = array_search('--reason', $argv, true);
    $reason = $reasonAt === false ? '' : trim((string)($argv[$reasonAt + 1] ?? ''));
    $removedAt = array_search('--removed', $argv, true);
    $removed = $removedAt === false ? [] : array_values(array_filter(array_map('trim', explode(',', (string)($argv[$removedAt + 1] ?? '')))));
    if (!isset($data['items'][$item]) || !in_array($decision, ['apply', 'defer', 'keep'], true) || $reason === ''
        || ($removedAt !== false && ($decision !== 'apply' || $removed === [] || array_diff($removed, $data['items'][$item]['usedIn']) !== []))) {
        fwrite(STDERR, "Usage: deprecations.php decide <item from the table> apply|defer|keep --reason <text> [--removed <usedIn file>,...] (--removed only with apply, for files of the item)\n");
        exit(2);
    }
    if (($data['items'][$item]['decision'] ?? null) !== $decision) {
        unset($data['items'][$item]['check'], $data['items'][$item]['accepted']);
    }
    $data['items'][$item]['decision'] = $decision;
    $data['items'][$item]['reason'] = $reason;
    if ($removed !== []) {
        $data['items'][$item]['removed'] = $removed;
    } else {
        unset($data['items'][$item]['removed']);
    }
    dep_save($stateDir, $data);
    echo "Recorded: $item $decision\n";
    exit(0);
}

if ($mode === 'check' || $mode === 'accept') {
    $item = $argv[2] ?? '';
    $decision = $data['items'][$item]['decision'] ?? null;
    $reason = dep_option($argv, '--reason');
    if ($mode === 'accept') {
        if (!isset(dep_unverified($data)[$item]) || $reason === '') {
            fwrite(STDERR, "Usage: deprecations.php accept <item> --reason <the developer's reason> (for an applied item whose check is blocked)\n");
            exit(2);
        }
        $data['items'][$item]['accepted'] = $reason;
        dep_save($stateDir, $data);
        echo "Recorded: $item applied-unverified, accepted\n";
        exit(0);
    }
    $result = $argv[3] ?? '';
    $flow = dep_option($argv, '--flow');
    $evidence = dep_option($argv, '--evidence');
    if ($decision !== 'apply' || !in_array($result, DEP_CHECK_RESULTS, true) || $flow === '' || $evidence === '' || ($result === 'blocked') !== ($reason !== '')) {
        fwrite(STDERR, "Usage: deprecations.php check <applied item> passed|blocked --flow <page or flow that exercises the stack> --evidence <text> [--reason <why the check was blocked>] (--reason only with blocked)\n");
        exit(2);
    }
    $data['items'][$item]['check'] = ['result' => $result, 'flow' => $flow, 'reason' => $reason, 'evidence' => $evidence];
    unset($data['items'][$item]['accepted']);
    dep_save($stateDir, $data);
    echo "Recorded: $item check $result\n";
    exit(0);
}

$problems = [];
$notChecked = [];
// The table must cover the current plugin-usage-report.json: each item of it, with the same files.
$reportFile = $stateDir . '/plugin-usage-report.json';
$report = is_file($reportFile) ? json_decode((string)file_get_contents($reportFile), true) : null;
if (!is_array($report)) {
    fwrite(STDERR, "plugin-usage-report.json not found or not readable: verify compares the table with it. Run check-plugin-usage.php.\n");
    exit(2);
}
$reportItems = array_merge(
    array_map(static fn ($d): string => (string)($d['plugin'] ?? ''), (array)($report['deprecated'] ?? [])),
    array_map(static fn ($p): string => (string)($p['projectPlugin'] ?? ''), (array)($report['projectPluginsNeedingPorting'] ?? []))
);
foreach (array_filter($reportItems) as $name) {
    if (!isset($data['items'][$name])) {
        $problems[] = "$name is in plugin-usage-report.json but not in the table: run deprecations.php table again, then decide it";
    }
}
foreach ((array)($report['deprecated'] ?? []) as $d) {
    $name = (string)($d['plugin'] ?? '');
    $reportFiles = array_map('strval', (array)($d['usedIn'] ?? []));
    $tableFiles = array_map('strval', (array)($data['items'][$name]['usedIn'] ?? []));
    sort($reportFiles);
    sort($tableFiles);
    if (isset($data['items'][$name]) && $reportFiles !== $tableFiles) {
        $problems[] = "$name: the usedIn files in plugin-usage-report.json differ from the table: run deprecations.php table again (decisions and hand-filled columns stay)";
    }
}
$unverified = dep_unverified($data);
foreach ($data['items'] as $name => $item) {
    $text = array_map(static fn (string $f): string => dep_text($root, (string)$f), $item['usedIn']);
    $wired = $item['usedIn'] !== [] && dep_names_class($text, $name);
    if (($item['decision'] ?? null) === 'apply' && !isset($item['check'])) {
        $problems[] = "$name is applied, but no check of the page or flow that exercises the stack is recorded: deprecations.php check $name passed|blocked --flow <page or flow> --evidence <text>";
    } elseif (isset($unverified[$name]) && trim((string)($item['accepted'] ?? '')) === '') {
        $problems[] = "$name is applied-unverified ({$unverified[$name]}): the developer decides: deprecations.php accept $name --reason <text>, or revert the swap";
    }
    if (($item['decision'] ?? null) !== null && $item['usedIn'] === []) {
        $notChecked[] = $name;
        continue;
    }
    switch ($item['decision'] ?? null) {
        case null:
            $problems[] = "$name has no decision";
            break;
        case 'apply':
            foreach ($item['usedIn'] as $file) {
                if (!is_file($root . '/' . $file) && !in_array($file, (array)($item['removed'] ?? []), true)) {
                    $problems[] = "$name is applied, but the usedIn file is not found: $file (record a removal with decide … apply --reason <text> --removed $file)";
                }
            }
            if ($wired) {
                $problems[] = "$name is applied but still in " . implode(', ', $item['usedIn']);
            }
            break;
        default:
            if (!$wired && $item['usedIn'] !== []) {
                $problems[] = "$name is {$item['decision']} but no longer in " . implode(', ', $item['usedIn']);
            }
    }
}
foreach ($notChecked as $name) {
    echo "Not checked against the code (no usedIn file; a project plugin to port): $name\n";
}
if ($unverified !== []) {
    echo "Applied without a passed check (the report lists each in section 12 as not proven):\n";
}
foreach ($unverified as $name => $reason) {
    $accepted = trim((string)($data['items'][$name]['accepted'] ?? ''));
    echo '  - not-proven: ' . dep_short($name) . " — $reason" . ($accepted === '' ? '' : " (accepted: $accepted)") . "\n";
}
exit(spryker_upgrade_verdict('Deprecation decisions', $problems, $stateDir . '/deprecations-verify.txt', $root, count($data['items'])));

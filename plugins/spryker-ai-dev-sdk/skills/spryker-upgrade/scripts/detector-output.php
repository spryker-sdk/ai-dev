<?php

/**
 * Standard output of the spryker-upgrade detectors: one verdict line with the count of each
 * category, at most --limit findings of one line each (with the field to act on), one action line per
 * category for the fix or command that is the same for each of its findings, and the complete command
 * for the findings that were not printed. The report file keeps the full list; its path is not
 * printed. `--category <name>` prints only the findings of that category.
 *
 * A finding line leaves out what follows from another field of the same line: the file of a class
 * that is in src/<namespace path>.php, and the namespace of a parent class that differs only in its
 * root (`Spryker\…`). A legend line says so when a line uses it.
 *
 * Detectors without a snapshot of their own keep their Phase 0 result: `--baseline` writes a copy of
 * the report as `<name>-baseline.json` and refuses to replace an existing copy without `--force`; a
 * later run marks each finding `inBaseline` in its report, prints only the new findings (`[new]`)
 * and counts the ones Phase 0 already had.
 */

declare(strict_types=1);

const SPRYKER_UPGRADE_DEFAULT_LIMIT = 10;
const SPRYKER_UPGRADE_FIELD_LENGTH = 120;

/**
 * Remove `--limit N` (`--limit=N`), `--category <name>` (`--category=a,b`, repeatable) and, when the
 * detector takes them, `--baseline` and `--force` from $argv.
 *
 * @param list<string> $argv
 *
 * @return array{limit: int, baseline: bool, force: bool, categories: list<string>}
 */
function spryker_upgrade_output_options(array &$argv, bool $takesBaseline = false): array
{
    $options = ['limit' => SPRYKER_UPGRADE_DEFAULT_LIMIT, 'baseline' => false, 'force' => false, 'categories' => []];
    $kept = [];
    for ($i = 0; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--limit' || str_starts_with($arg, '--limit=')) {
            $value = $arg === '--limit' ? (string)($argv[++$i] ?? '') : substr($arg, 8);
            if (!ctype_digit($value)) {
                fwrite(STDERR, "--limit takes a number (0 prints the counts only)\n");
                exit(2);
            }
            $options['limit'] = (int)$value;
            continue;
        }
        if ($arg === '--category' || str_starts_with($arg, '--category=')) {
            $value = $arg === '--category' ? (string)($argv[++$i] ?? '') : substr($arg, 11);
            $names = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $n): bool => $n !== ''));
            if ($names === []) {
                fwrite(STDERR, "--category takes a category name of the verdict line (comma list or repeated)\n");
                exit(2);
            }
            array_push($options['categories'], ...$names);
            continue;
        }
        if ($takesBaseline && $arg === '--baseline') {
            $options['baseline'] = true;
            continue;
        }
        if ($takesBaseline && $arg === '--force') {
            $options['force'] = true;
            continue;
        }
        $kept[] = $arg;
    }
    $argv = $kept;
    spryker_upgrade_category_filter($options['categories']);
    spryker_upgrade_rerun_args(array_slice($kept, 1));

    return $options;
}

/**
 * The categories `--category` selects for this process; an empty list prints every category.
 *
 * @param list<string>|null $set the new filter, or null to read it
 *
 * @return list<string>
 */
function spryker_upgrade_category_filter(?array $set = null): array
{
    static $categories = [];
    if ($set !== null) {
        $categories = array_values(array_unique(array_map(static fn (string $c): string => strtolower(trim($c, '[] ')), $set)));
    }

    return $categories;
}

/**
 * The arguments of this detector run without the output options, `--baseline` and `--force`: the
 * base of the rerun command that the summary prints.
 *
 * @param list<string>|null $set the arguments, or null to read them
 *
 * @return list<string>
 */
function spryker_upgrade_rerun_args(?array $set = null): array
{
    static $args = [];
    if ($set !== null) {
        $args = array_values($set);
    }

    return $args;
}

/**
 * The file of a class that follows the namespace: src/<namespace path>.php.
 */
function spryker_upgrade_class_file(string $class): string
{
    return 'src/' . str_replace('\\', '/', ltrim($class, '\\')) . '.php';
}

/**
 * Was a short form used in a printed line, so that the legend line is printed?
 *
 * @param string|null $set 'file' or 'parent' to mark the form as used, or null to read the marks
 *
 * @return array<string, true>
 */
function spryker_upgrade_short_forms(?string $set = null): array
{
    static $used = [];
    if ($set !== null) {
        $used[$set] = true;
    }

    return $used;
}

/**
 * ' in <file>' for a finding line, or '' when the file follows from the class name.
 */
function spryker_upgrade_file_suffix(string $class, string $file): string
{
    if ($file === '' || $file === spryker_upgrade_class_file($class)) {
        spryker_upgrade_short_forms('file');

        return '';
    }

    return ' in ' . $file;
}

/**
 * The parent class of $class: `<Root>\…` when it differs only in the namespace root, else in full.
 */
function spryker_upgrade_parent_ref(string $class, string $parent): string
{
    $classParts = explode('\\', ltrim($class, '\\'), 2);
    $parentParts = explode('\\', ltrim($parent, '\\'), 2);
    if (count($classParts) === 2 && count($parentParts) === 2 && $classParts[1] === $parentParts[1] && $classParts[0] !== $parentParts[0]) {
        spryker_upgrade_short_forms('parent');

        return $parentParts[0] . '\\…';
    }

    return ltrim($parent, '\\');
}

/**
 * The command that prints the findings of $categories: this detector with its arguments, and the
 * environment variables that select the project and the state directory.
 *
 * @param list<string> $categories
 */
function spryker_upgrade_rerun_command(string $script, array $categories, int $limit): string
{
    $parts = [];
    $cwd = (string)getcwd();
    foreach (['SPRYKER_PROJECT_ROOT', 'SPRYKER_UPGRADE_STATE_DIR'] as $variable) {
        $value = getenv($variable);
        if (!is_string($value) || $value === '') {
            continue;
        }
        $real = realpath($value) ?: $value;
        if ($real === $cwd || ($variable === 'SPRYKER_UPGRADE_STATE_DIR' && $real === $cwd . '/.spryker-upgrade/state')) {
            continue;
        }
        if (str_starts_with($real, $cwd . '/')) {
            $value = substr($real, strlen($cwd) + 1);
        }
        $parts[] = $variable . '=' . (preg_match('/^[\w.\/=:,@-]+$/', $value) === 1 ? $value : escapeshellarg($value));
    }
    $parts[] = 'php $UP/' . $script;
    foreach (spryker_upgrade_rerun_args() as $arg) {
        $parts[] = preg_match('/^[\w.\/=:,@-]+$/', $arg) === 1 ? $arg : escapeshellarg($arg);
    }
    $parts[] = '--category ' . implode(',', $categories);
    $parts[] = '--limit ' . $limit;

    return implode(' ', $parts);
}

/**
 * The category name that `--category` takes: without brackets, lower case.
 */
function spryker_upgrade_category_key(string $category): string
{
    return strtolower(trim($category, '[] '));
}

/**
 * One field of a finding line: whitespace collapsed, cut to about $max characters.
 */
function spryker_upgrade_short(string $text, int $max = SPRYKER_UPGRADE_FIELD_LENGTH): string
{
    $text = trim((string)preg_replace('/\s+/', ' ', $text));

    return strlen($text) > $max ? rtrim(substr($text, 0, $max - 3)) . '...' : $text;
}

/**
 * Stop a `--baseline` run that would replace an existing Phase 0 result (exit 2). `--force` records
 * it again.
 */
function spryker_upgrade_guard_baseline(string $stateDir, string $name, bool $force): void
{
    if ($force || !is_file($stateDir . '/' . $name . '-baseline.json')) {
        return;
    }
    fwrite(STDERR, sprintf(
        "%s-baseline.json exists: a Phase 0 result is recorded once, before the update. Run without --baseline to compare with it, or add --force to record it again.\n",
        $name
    ));
    exit(2);
}

/**
 * Keep or compare the Phase 0 result of a detector without a snapshot of its own.
 *
 * With $record the report payload is written to `<name>-baseline.json` and null is returned. Without
 * it, each list in $lists gets `inBaseline` on every entry whose key (from $key) is in the baseline
 * copy; null when there is no baseline copy.
 *
 * @param array<string, mixed> $payload the report payload
 * @param list<string> $lists the payload keys that hold finding lists
 * @param callable(string, array<string, mixed>): string $key list name and entry → finding key
 *
 * @return array<string, mixed>|null the payload with `inBaseline` marks, or null
 */
function spryker_upgrade_compare_with_baseline(string $stateDir, string $name, array $payload, array $lists, callable $key, bool $record): ?array
{
    $file = $stateDir . '/' . $name . '-baseline.json';
    if ($record) {
        file_put_contents($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return null;
    }
    $baseline = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($baseline)) {
        return null;
    }
    foreach ($lists as $list) {
        $known = [];
        foreach ((array)($baseline[$list] ?? []) as $entry) {
            $known[$key($list, (array)$entry)] = true;
        }
        foreach ((array)($payload[$list] ?? []) as $index => $entry) {
            $payload[$list][$index]['inBaseline'] = isset($known[$key($list, (array)$entry)]);
        }
    }
    $payload['baseline'] = basename($file);

    return $payload;
}

/**
 * The line that says a detector has findings but no Phase 0 result to compare them with, or that the
 * Phase 0 result is not valid JSON; null when this run records the Phase 0 result, when the result
 * exists, or when there is nothing to compare.
 */
function spryker_upgrade_baseline_note(string $stateDir, string $name, bool $record, bool $hasFindings): ?string
{
    $file = $stateDir . '/' . $name . '-baseline.json';
    if ($record) {
        return null;
    }
    if (is_file($file) && !is_array(json_decode((string)file_get_contents($file), true))) {
        return sprintf('NOTE: %s-baseline.json is not valid JSON: the list does not tell new findings from the ones the project already had. Restore the file, or record it again with --baseline --force before the update.', $name);
    }
    if (!$hasFindings || is_file($file)) {
        return null;
    }

    return sprintf('NOTE: no Phase 0 result (%s-baseline.json): the list does not tell new findings from the ones the project already had. Phase 0 runs this detector with --baseline.', $name);
}

/**
 * At most $limit findings for the summary: the first finding of each category, then the others in
 * their order, so a category with few findings is not hidden behind one with many.
 *
 * @param list<array{category: string, text: string, inBaseline: ?bool}> $findings
 *
 * @return list<array{category: string, text: string, inBaseline: ?bool}>
 */
function spryker_upgrade_pick_findings(array $findings, int $limit): array
{
    $picked = [];
    $seen = [];
    foreach ($findings as $index => $finding) {
        if (count($picked) < $limit && !isset($seen[$finding['category']])) {
            $seen[$finding['category']] = true;
            $picked[$index] = $finding;
        }
    }
    foreach ($findings as $index => $finding) {
        if (count($picked) >= $limit) {
            break;
        }
        $picked[$index] ??= $finding;
    }
    ksort($picked);

    return array_values($picked);
}

/**
 * One finding for the summary: its category, its one-line text, and whether Phase 0 had it (null
 * when there is no Phase 0 result to compare with).
 *
 * @param array<string, mixed> $entry
 *
 * @return array{category: string, text: string, inBaseline: ?bool}
 */
function spryker_upgrade_finding(string $category, string $text, array $entry = []): array
{
    return [
        'category' => $category,
        'text' => trim((string)preg_replace('/\s+/', ' ', $text)),
        'inBaseline' => array_key_exists('inBaseline', $entry) ? (bool)$entry['inBaseline'] : null,
    ];
}

/**
 * Print the verdict line, at most $limit findings (only the new ones when Phase 0 is compared; at
 * least one of each category while the limit allows), one action line for each printed category
 * that has one, the command for the findings that were not printed, the legend of the short forms
 * and the notes. With `--category` only the findings of those categories are printed, the Phase 0
 * ones marked too; a name that is not a category of this detector exits 2. The report file is not
 * printed.
 *
 * @param bool $found the detector's exit-1 condition: FOUND, else OK
 * @param array<string, int> $counts category label → count, printed as is
 * @param list<array{category: string, text: string, inBaseline: ?bool}> $findings
 * @param list<string> $notes extra lines the agent must act on
 * @param array<string, string> $actions category → the fix or command that is the same for each of
 *        its findings, with <placeholders> for the parts of the finding line
 * @param list<string>|null $categoryNames every category this detector reports (null: the ones in $findings)
 */
function spryker_upgrade_print_summary(string $detector, bool $found, array $counts, array $findings, ?string $reportFile, string $root, int $limit, array $notes = [], array $actions = [], ?array $categoryNames = null): void
{
    $script = strtok($detector, ' ') . '.php';
    $parts = [];
    foreach ($counts as $label => $count) {
        $parts[] = "$label $count";
    }
    $compared = array_filter($findings, static fn (array $f): bool => $f['inBaseline'] !== null);
    $old = count(array_filter($compared, static fn (array $f): bool => $f['inBaseline'] === true));
    $line = rtrim(sprintf('%s: %s %s', $detector, $found ? 'FOUND' : 'OK', implode(', ', $parts)));
    $categories = spryker_upgrade_category_filter();
    $known = [];
    $knownKeys = [];
    foreach (array_merge($categoryNames ?? [], array_column($findings, 'category')) as $name) {
        $known[spryker_upgrade_category_key($name)] = trim($name, '[] ');
        $knownKeys[spryker_upgrade_category_key($name)] = true;
        $knownKeys[strtolower(strtok(trim($name, '[] '), ' ') ?: '')] = true;
    }
    $unknown = array_values(array_filter($categories, static fn (string $c): bool => !isset($knownKeys[$c])));
    if ($unknown !== []) {
        fwrite(STDERR, sprintf(
            "--category %s: not a category of %s. Categories: %s\n",
            implode(',', $unknown),
            strtok($detector, ' '),
            $known === [] ? '(none)' : implode(', ', array_values($known))
        ));
        exit(2);
    }
    $all = $findings;
    if ($compared !== []) {
        $line .= sprintf(' (%d new, %d in Phase 0)', count($findings) - $old, $old);
        if ($categories === []) {
            $findings = array_values(array_filter($findings, static fn (array $f): bool => $f['inBaseline'] !== true));
        }
    }
    echo $line . "\n";

    $inCategories = static fn (array $f): bool => $categories === []
        || in_array(spryker_upgrade_category_key($f['category']), $categories, true)
        || in_array(strtolower(strtok(trim($f['category'], '[] '), ' ') ?: ''), $categories, true);
    if ($categories !== []) {
        $findings = array_values(array_filter($findings, $inCategories));
        if ($findings === []) {
            printf("  (no finding in --category %s)\n", implode(',', $categories));
        }
    }
    $picked = spryker_upgrade_pick_findings(array_values($findings), $limit);
    foreach ($picked as $finding) {
        $mark = match ($finding['inBaseline']) {
            false => '[new] ',
            true => '[Phase 0] ',
            null => '',
        };
        echo '  ' . $mark . $finding['category'] . ' ' . $finding['text'] . "\n";
    }
    $printed = [];
    foreach ($picked as $finding) {
        $printed[$finding['category']] = true;
    }
    foreach (array_keys($printed) as $category) {
        if (isset($actions[$category])) {
            printf("  For each %s: %s\n", trim($category, '[] '), $actions[$category]);
        }
    }
    if ($limit > 0 && count($findings) > $limit) {
        $notPrinted = [];
        $pickedKeys = array_map(static fn (array $f): string => json_encode($f), $picked);
        foreach ($findings as $finding) {
            $key = json_encode($finding);
            $index = array_search($key, $pickedKeys, true);
            if ($index !== false) {
                unset($pickedKeys[$index]);
                continue;
            }
            $notPrinted[] = $finding;
        }
        $moreCategories = [];
        foreach ($notPrinted as $finding) {
            $moreCategories[spryker_upgrade_category_key($finding['category'])] = trim($finding['category'], '[] ');
        }
        $total = count(array_filter($all, static fn (array $f): bool => isset($moreCategories[spryker_upgrade_category_key($f['category'])])));
        printf("  (%d more: %s)\n", count($notPrinted), spryker_upgrade_rerun_command($script, array_values($moreCategories), $total));
    }
    $forms = $picked === [] ? [] : spryker_upgrade_short_forms();
    $legend = array_values(array_filter([
        isset($forms['file']) ? 'no `in <file>`: the class file is src/<namespace path>.php' : null,
        isset($forms['parent']) ? '`<Root>\\…`: the same class under that namespace root' : null,
    ]));
    if ($legend !== []) {
        echo '  (' . implode('; ', $legend) . ")\n";
    }
    foreach ($notes as $note) {
        echo $note . "\n";
    }
}

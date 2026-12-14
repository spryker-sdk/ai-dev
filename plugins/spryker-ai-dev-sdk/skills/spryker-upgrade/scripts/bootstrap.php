<?php

/**
 * Shared bootstrap for the spryker-upgrade detectors.
 *
 * The scripts ship with the plugin/skill, but every path they read and write belongs to the
 * *project* being upgraded — which is a different directory. So nothing here may be derived from
 * __DIR__: the project root comes from the working directory (or an explicit override), and the
 * state directory lives inside the project so baselines survive between phases.
 *
 * Overrides:
 *   SPRYKER_PROJECT_ROOT      absolute path to the project root (skips discovery)
 *   SPRYKER_UPGRADE_STATE_DIR absolute path for snapshots/reports (default <root>/.spryker-upgrade/state)
 */

declare(strict_types=1);

// PHP 7.4 and 8.0: the string functions of PHP 8.0 that this file and detector-output.php use.
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool
    {
        return $needle === '' || (strlen($needle) <= strlen($haystack) && substr_compare($haystack, $needle, -strlen($needle)) === 0);
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

/**
 * Locate the Spryker project root: the nearest ancestor of the working directory that has a
 * composer.json plus a project source or config tree. Never falls back to the script's own
 * directory — a detector that silently scanned the plugin instead of the project would report a
 * clean run for the wrong codebase.
 */
function spryker_upgrade_project_root(): string
{
    $explicit = getenv('SPRYKER_PROJECT_ROOT');
    if (is_string($explicit) && $explicit !== '') {
        $real = realpath($explicit);
        if ($real === false || !is_file($real . '/composer.json')) {
            fwrite(STDERR, "SPRYKER_PROJECT_ROOT does not point at a composer project: $explicit\n");
            exit(2);
        }

        return $real;
    }

    $dir = (string)getcwd();
    while (true) {
        if (
            is_file($dir . '/composer.json')
            && (is_dir($dir . '/src/Pyz') || is_dir($dir . '/config/Shared') || is_dir($dir . '/src/Orm'))
        ) {
            return $dir;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }

    fwrite(
        STDERR,
        "Could not find a Spryker project root above the current directory.\n"
        . "Run these scripts from the project root, or set SPRYKER_PROJECT_ROOT.\n"
    );
    exit(2);
}

/**
 * Where baselines and reports live. Inside the project (they describe the project and must survive
 * across phases), and self-gitignoring so no snapshot, vendor baseline or merge artifact can ever
 * be staged by `git add -A`.
 */
function spryker_upgrade_state_dir(string $projectRoot): string
{
    $stateDir = spryker_upgrade_state_path($projectRoot);

    if (!is_dir($stateDir)) {
        mkdir($stateDir, 0775, true);
    }
    $ignoreRoot = dirname($stateDir);
    $realIgnoreRoot = realpath($ignoreRoot);
    $realRoot = realpath($projectRoot);
    if (
        $realIgnoreRoot !== false && $realRoot !== false
        && str_starts_with($realIgnoreRoot . '/', $realRoot . '/') && $realIgnoreRoot !== $realRoot
        && !is_file($ignoreRoot . '/.gitignore')
    ) {
        file_put_contents($ignoreRoot . '/.gitignore', "*\n");
    }

    return $stateDir;
}

/**
 * The state directory path, without creating it. Use it to read state before the input is valid,
 * so a usage error writes nothing.
 */
function spryker_upgrade_state_path(string $projectRoot): string
{
    $explicit = getenv('SPRYKER_UPGRADE_STATE_DIR');

    return is_string($explicit) && $explicit !== ''
        ? $explicit
        : $projectRoot . '/.spryker-upgrade/state';
}

/**
 * Project-relative path for output, so reports stay readable regardless of where the scripts live.
 */
function spryker_upgrade_rel(string $path, string $projectRoot): string
{
    return str_replace($projectRoot . '/', '', $path);
}

/**
 * Reads `KernelConstants::PROJECT_NAMESPACES` from PHP config code with the tokenizer, in order. A
 * plain assignment of a list of string literals sets the list; `[] = '<Name>'` appends a name. Any
 * other form (a call such as explode(getenv()), an assignment inside a block such as `if`, `+=`,
 * `??=`) makes the list uncertain.
 *
 * @return array{found: bool, list: list<string>, uncertain: ?string} uncertain: the reason, with the line
 */
function spryker_upgrade_read_project_namespaces(string $code): array
{
    $tokens = array_values(array_filter(
        token_get_all($code),
        static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)
    ));
    $text = static fn ($t): string => is_array($t) ? $t[1] : $t;
    $result = ['found' => false, 'list' => [], 'uncertain' => null];
    $depth = 0;
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $text($tokens[$i]);
        if ($t === '{' || (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            continue;
        }
        if ($t === '}') {
            $depth = max(0, $depth - 1);
            continue;
        }
        if (!preg_match('/(^|::)PROJECT_NAMESPACES$/', $t) || $text($tokens[$i + 1] ?? '') !== ']') {
            continue;
        }
        $line = is_array($tokens[$i]) ? $tokens[$i][2] : 0;
        $result['found'] = true;
        $j = $i + 2;
        $append = false;
        if ($text($tokens[$j] ?? '') === '[' && $text($tokens[$j + 1] ?? '') === ']') {
            $append = true;
            $j += 2;
        }
        // The list passed to a function (array_unshift, array_push, array_splice, unset, by reference) cannot be evaluated.
        for ($k = $i - 1; $k >= 0 && $text($tokens[$k]) !== '['; $k--) {
        }
        $before = $text($tokens[$k - 2] ?? '');
        if (in_array($before, ['(', ',', '&'], true)) {
            $result['uncertain'] = "line {$line}: PROJECT_NAMESPACES passed to a function";
            continue;
        }
        if ($text($tokens[$j] ?? '') !== '=') {
            // A read (for example `$config[...PROJECT_NAMESPACES] ?? []`) is no assignment; other operators are uncertain.
            $op = $text($tokens[$j] ?? '');
            if (in_array($op, ['+=', '??=', '.='], true) || (is_array($tokens[$j] ?? null) && in_array($tokens[$j][0], [T_PLUS_EQUAL, T_COALESCE_EQUAL], true))) {
                $result['uncertain'] = "line {$line}: `{$op}` on PROJECT_NAMESPACES";
            }
            continue;
        }
        if ($depth > 0) {
            $result['uncertain'] = "line {$line}: an assignment inside a block (if, function, loop)";
            continue;
        }
        $value = [];
        for ($k = $j + 1; $k < $n && $text($tokens[$k]) !== ';'; $k++) {
            $value[] = $tokens[$k];
        }
        $i = $k;
        $names = [];
        $shape = '';
        foreach ($value as $v) {
            if (is_array($v) && $v[0] === T_CONSTANT_ENCAPSED_STRING) {
                $names[] = substr($v[1], 1, -1);
                $shape .= 'S';
            } else {
                $shape .= $text($v) === ',' ? ',' : (in_array(strtolower($text($v)), ['[', ']', 'array', '(', ')'], true) ? strtolower($text($v)) : '?');
            }
        }
        if ($append && $shape === 'S') {
            $result['list'][] = $names[0];
        } elseif (!$append && preg_match('/^(\[(S,)*S?,?\]|array\((S,)*S?,?\))$/', $shape)) {
            $result['list'] = $names;
            $result['uncertain'] = null;
        } else {
            $result['uncertain'] = "line {$line}: a value that is not a list of names";
        }
    }
    $result['list'] = array_values(array_unique(array_filter($result['list'], static fn (string $s): bool => (bool)preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $s))));

    return $result;
}

/**
 * The project's own namespaces: the `KernelConstants::PROJECT_NAMESPACES` entries of
 * config/Shared/config_default.php that have a `src/<Ns>/` directory, else `Pyz`. With $strict, a
 * list that cannot be read with certainty is exit 2 instead of `Pyz`.
 *
 * @return list<string>
 */
function spryker_upgrade_project_namespaces(string $projectRoot, bool $strict = false): array
{
    $configFile = $projectRoot . '/config/Shared/config_default.php';
    $read = spryker_upgrade_read_project_namespaces(is_file($configFile) ? (string)file_get_contents($configFile) : '');
    if ($strict && $read['uncertain'] !== null) {
        fwrite(STDERR, "PROJECT_NAMESPACES in config/Shared/config_default.php cannot be read with certainty ({$read['uncertain']}).\n");
        exit(2);
    }
    $namespaces = array_values(array_filter($read['list'], static fn (string $name): bool => is_dir($projectRoot . '/src/' . $name)));

    return $namespaces === [] ? ['Pyz'] : $namespaces;
}

/**
 * The classes that `use` lines import, by lower-case alias: single, aliased, comma lists and group
 * forms (`use A\{B as C, D}`). `use function` and `use const` are left out.
 *
 * @return array<string, string> lower-case alias => fully qualified name
 */
function spryker_upgrade_use_map(string $code): array
{
    $code = spryker_upgrade_strip_comments($code);
    $map = [];
    if (!preg_match_all('/^\s*use\s+(?!function\b|const\b)([^;]+);/mi', $code, $all)) {
        return $map;
    }
    foreach ($all[1] as $statement) {
        $statement = (string)preg_replace('/\s+/', ' ', trim($statement));
        $items = [];
        if (preg_match('/^\\\\?([A-Za-z0-9_\\\\]+?)\\\\?\s*\{(.*)\}$/', $statement, $g)) {
            foreach (explode(',', $g[2]) as $item) {
                if (trim($item) !== '') {
                    $items[] = rtrim($g[1], '\\') . '\\' . trim($item);
                }
            }
        } else {
            $items = array_map('trim', explode(',', $statement));
        }
        foreach ($items as $item) {
            if (!preg_match('/^\\\\?([A-Za-z0-9_\\\\]+?)(?:\s+as\s+([A-Za-z0-9_]+))?$/i', trim($item), $u)) {
                continue;
            }
            $fqcn = trim($u[1], '\\');
            $alias = ($u[2] ?? '') !== '' ? $u[2] : substr($fqcn, (int)strrpos('\\' . $fqcn, '\\'));
            $map[strtolower($alias)] = $fqcn;
        }
    }

    return $map;
}

/** PHP code without comments; strings stay. */
function spryker_upgrade_strip_comments(string $code): string
{
    $out = '';
    foreach (@token_get_all($code) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $out .= str_repeat("\n", substr_count($token[1], "\n"));
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }

    return $out;
}

/** The namespace a class name means in a file: `\Full`, an imported alias (also as the first segment), or the file namespace. */
function spryker_upgrade_resolve_class(string $name, array $uses, string $namespace): string
{
    if ($name[0] === '\\') {
        return substr($name, 1);
    }
    $first = strtolower(explode('\\', $name)[0]);
    if (isset($uses[$first])) {
        return $uses[$first] . substr($name, strlen($first));
    }

    return $namespace === '' ? $name : $namespace . '\\' . $name;
}

/**
 * Every class a PHP file names, as lower-case fully qualified names: the imported classes, the full
 * names in the code, and names resolved through the `use` lines and the namespace. Comments and
 * strings do not count.
 *
 * @return list<string>
 */
function spryker_upgrade_class_refs(string $code): array
{
    $uses = spryker_upgrade_use_map($code);
    $namespace = preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', spryker_upgrade_strip_comments($code), $m) ? $m[1] : '';
    $refs = array_map('strtolower', array_values($uses));
    $tokens = @token_get_all($code);
    $inUse = false;
    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            if ($token === ';') {
                $inUse = false;
            }
            continue;
        }
        // A closure `use (...)` follows `)` and lists variables only: skip only import and trait `use` lines.
        if ($token[0] === T_USE && spryker_upgrade_previous_token($tokens, $index) !== ')') {
            $inUse = true;
        }
        if ($inUse || $token[0] === T_NAMESPACE) {
            continue;
        }
        $kind = $token[0];
        if ((defined('T_NAME_FULLY_QUALIFIED') && $kind === T_NAME_FULLY_QUALIFIED) || (defined('T_NAME_QUALIFIED') && $kind === T_NAME_QUALIFIED)) {
            $refs[] = strtolower(spryker_upgrade_resolve_class($token[1], $uses, $namespace));
        } elseif ($kind === T_CONSTANT_ENCAPSED_STRING && preg_match('/^[\'"]\\\\{0,2}((?:[A-Za-z_]\w*\\\\{1,2})+[A-Za-z_]\w*)[\'"]$/', $token[1], $str)) {
            // A full class name in a string (`new $class()`, `$class::create()`).
            $refs[] = strtolower((string)preg_replace('/\\\\+/', '\\', $str[1]));
        } elseif ($kind === T_STRING && isset($uses[strtolower($token[1])])) {
            $refs[] = strtolower($uses[strtolower($token[1])]);
        } elseif ($kind === T_STRING && $namespace !== '' && spryker_upgrade_class_position($tokens, $index)) {
            $refs[] = strtolower($namespace . '\\' . $token[1]);
        }
    }

    return array_values(array_unique($refs));
}

/** The token before $index that is not whitespace or a comment, as a string; null at the start. */
function spryker_upgrade_previous_token(array $tokens, int $index): ?string
{
    for ($i = $index - 1; $i >= 0; $i--) {
        if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
    }

    return null;
}

/** Whether the name token at $index stands where a class name stands: after new, extends, implements, instanceof, or before `::`. */
function spryker_upgrade_class_position(array $tokens, int $index): bool
{
    for ($i = $index - 1; $i >= 0 && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE; $i--) {
    }
    for ($j = $index + 1; $j < count($tokens) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++) {
    }
    $before = $i >= 0 && is_array($tokens[$i]) ? $tokens[$i][0] : null;
    $after = $tokens[$j] ?? null;

    return in_array($before, [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF], true)
        || (is_array($after) && $after[0] === T_DOUBLE_COLON);
}

/**
 * The parent classes of the classes a PHP file declares, as lower-case fully qualified names.
 *
 * @return list<string>
 */
function spryker_upgrade_parent_classes(string $code): array
{
    $clean = spryker_upgrade_strip_comments($code);
    $uses = spryker_upgrade_use_map($clean);
    $namespace = preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $clean, $m) ? $m[1] : '';
    $parents = [];
    if (preg_match_all('/\bclass\s+[A-Za-z0-9_]+\s+extends\s+(\\\\?[A-Za-z0-9_\\\\]+)/i', $clean, $all)) {
        foreach ($all[1] as $name) {
            $parents[] = strtolower(spryker_upgrade_resolve_class($name, $uses, $namespace));
        }
    }

    return $parents;
}

/**
 * Why a file that is about to be written resolves outside the project root, or null. Each existing
 * part of the path is resolved with its symlinks: a symlinked file, folder on the way, or a broken
 * link is refused.
 */
function spryker_upgrade_outside_root(string $projectRoot, string $file): ?string
{
    $root = realpath($projectRoot);
    if ($root === false) {
        return "project root not found: {$projectRoot}";
    }
    $path = $file;
    while (true) {
        if (is_link($path) || file_exists($path)) {
            $real = realpath($path);
            if ($real === false) {
                return "{$path} is a broken link";
            }
            if ($real !== $root && !str_starts_with($real . '/', $root . '/')) {
                return "{$path} resolves to {$real}, outside the project root";
            }
            if (is_link($path) && $path === $file) {
                return "{$path} is a symlink; a written file must not be one";
            }
        }
        $parent = dirname($path);
        if ($parent === $path || $path === $projectRoot) {
            return null;
        }
        $path = $parent;
    }
}

/**
 * Run git in the project root without a shell.
 *
 * @param list<string> $args
 *
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function spryker_upgrade_git(string $projectRoot, array $args): array
{
    $process = proc_open(
        array_merge(['git', '-C', $projectRoot, '-c', 'core.quotePath=false'], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        return [127, '', 'could not start git'];
    }
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

/**
 * The file holding the commit the upgrade started from (written once in Phase 0).
 */
function spryker_upgrade_base_ref_file(string $stateDir): string
{
    return $stateDir . '/base-ref';
}

/**
 * The recorded base commit, or null when Phase 0 has not recorded one.
 */
function spryker_upgrade_read_base_ref(string $stateDir): ?string
{
    $file = spryker_upgrade_base_ref_file($stateDir);
    if (!is_file($file)) {
        return null;
    }
    $ref = trim((string)file_get_contents($file));

    return $ref === '' ? null : $ref;
}

/**
 * Write `git rev-parse HEAD` to the base-ref file. An existing base ref is kept unless $force,
 * so re-running Phase 0 cannot move the base past the upgrade's own commits.
 *
 * @return array{ref: string, written: bool}
 */
function spryker_upgrade_record_base_ref(string $projectRoot, string $stateDir, bool $force = false): array
{
    $existing = spryker_upgrade_read_base_ref($stateDir);
    if ($existing !== null && !$force) {
        return ['ref' => $existing, 'written' => false];
    }
    [$code, $stdout, $stderr] = spryker_upgrade_git($projectRoot, ['rev-parse', 'HEAD']);
    if ($code !== 0) {
        fwrite(STDERR, "git rev-parse HEAD failed: " . trim($stderr) . "\n");
        exit(2);
    }
    $ref = trim($stdout);
    file_put_contents(spryker_upgrade_base_ref_file($stateDir), $ref . "\n");

    return ['ref' => $ref, 'written' => true];
}

/**
 * The rows of the markdown tables in a file, as lists of trimmed cells. Separator rows, the header
 * row of a table (its first row, when a separator row follows it directly) and rows whose first cell
 * is a `<placeholder>` are left out. An escaped `\|` stays inside its cell.
 *
 * @return list<list<string>>
 */
function spryker_upgrade_md_rows(string $file): array
{
    $rows = [];
    $tableRows = 0;
    $firstRowIndex = null;
    foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] !== '|') {
            $tableRows = 0;
            $firstRowIndex = null;
            continue;
        }
        if (preg_match('/^\|[\s:|-]+\|?$/', $line) && str_contains($line, '-')) {
            // Only the row directly above the separator, as the first row of its table, is a header.
            if ($tableRows === 1 && $firstRowIndex !== null && $firstRowIndex >= 0) {
                unset($rows[$firstRowIndex]);
            }
            $tableRows++;
            continue;
        }
        $tableRows++;
        $cells = array_map(
            static fn (string $cell): string => str_replace('\\|', '|', trim($cell)),
            preg_split('/(?<!\\\\)\|/', trim($line, '|')) ?: []
        );
        if (($cells[0] ?? '') === '' || $cells[0][0] === '<') {
            if ($tableRows === 1) {
                $firstRowIndex = -1;
            }
            continue;
        }
        $rows[] = $cells;
        if ($tableRows === 1) {
            $firstRowIndex = array_key_last($rows);
        }
    }

    return array_values($rows);
}

/**
 * Print the verdict lines (at most 12), write the detail to a state file, and return the exit code.
 *
 * @param list<string> $problems
 */
function spryker_upgrade_verdict(string $title, array $problems, string $detailFile, string $root, int $okCount = 0): int
{
    file_put_contents($detailFile, $title . "\n\n" . ($problems === [] ? "no problems\n" : '- ' . implode("\n- ", $problems) . "\n"));
    echo $title . ': ' . ($problems === [] ? 'OK' : count($problems) . ' problem(s)') . ($okCount > 0 ? " ($okCount checked)" : '') . "\n";
    foreach (array_slice($problems, 0, 9) as $problem) {
        echo '  - ' . spryker_upgrade_short($problem, 140) . "\n";
    }
    if (count($problems) > 9) {
        echo '  ... ' . (count($problems) - 9) . " more\n";
    }
    echo 'Detail: ' . spryker_upgrade_rel($detailFile, $root) . "\n";

    return $problems === [] ? 0 : 1;
}

require_once __DIR__ . '/detector-output.php';

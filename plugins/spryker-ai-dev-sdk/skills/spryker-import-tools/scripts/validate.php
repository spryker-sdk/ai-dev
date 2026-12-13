<?php

declare(strict_types=1);

/** validate.php — general consistency checks the AI/skill drives with parameters. */

/**
 * Read an RFC-4180 CSV into header + header-keyed rows. Self-contained
 * (fgetcsv with escape '' → pure RFC-4180, multi-line quoted fields handled).
 *
 * @return array{header: list<string>, rows: list<array<string,string>>}
 */
function validate_read_csv(string $path): array
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException("validate: cannot open '{$path}'");
    }
    $header = null;
    $rows = [];
    while (($record = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        if ($record === [null]) {
            continue;
        }
        if ($header === null) {
            $record[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $record[0]);
            $header = array_map('strval', $record);
            continue;
        }
        $row = [];
        foreach ($header as $i => $name) {
            $row[$name] = array_key_exists($i, $record) ? (string) $record[$i] : '';
        }
        $rows[] = $row;
    }
    fclose($handle);
    if ($header === null) {
        throw new RuntimeException("validate: '{$path}' is empty (no header row)");
    }

    return ['header' => $header, 'rows' => $rows];
}

/**
 * refs — for each row, each named column's value(s) must be in $allowed.
 * Empty cells are skipped (empty is "no reference", common and valid, e.g.
 * excluded_store_names). If $split is given, a cell is split into multiple
 * values, each checked (e.g. "US,CA" in included_store_names).
 *
 * A column absent from the header is itself a finding (value 'MISSING COLUMN')
 * — never a silent pass. A wrong/typo'd column name would otherwise check
 * nothing and report "ok".
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @param list<string> $columns
 * @param list<string> $allowed
 * @return list<array{row:int|string,column:string,value:string}> offending references
 */
function validate_refs(array $data, array $columns, array $allowed, ?string $split = null): array
{
    $set = array_fill_keys($allowed, true);
    $findings = [];
    foreach ($columns as $col) {
        if (!in_array($col, $data['header'], true)) {
            $findings[] = ['row' => 'header', 'column' => $col, 'value' => 'MISSING COLUMN'];
        }
    }
    foreach ($data['rows'] as $i => $row) {
        foreach ($columns as $col) {
            $cell = $row[$col] ?? '';
            if ($cell === '') {
                continue;
            }
            $values = $split !== null ? explode($split, $cell) : [$cell];
            foreach ($values as $value) {
                $value = trim($value);
                if ($value !== '' && !isset($set[$value])) {
                    $findings[] = ['row' => $i, 'column' => $col, 'value' => $value];
                }
            }
        }
    }

    return $findings;
}

/**
 * refs (composite) — the TUPLE of the named columns must exist as a tuple in the
 * reference set, unlike validate_refs which checks each column independently.
 * For cross-entity integrity like "a merchant assigned to a store": every
 * (merchant, store) in the child file must exist as a (merchant, store) row in
 * merchant_store. Column i is matched positionally against ref-column i.
 * A missing column is a finding; a row whose tuple parts are all empty is skipped.
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @param list<string> $columns
 * @param array<string,bool> $refKeys reference tuple-keys (built by validate_ref_tuples)
 * @return list<array{row:int|string,column:string,value:string}>
 */
function validate_refs_composite(array $data, array $columns, array $refKeys): array
{
    $findings = [];
    foreach ($columns as $col) {
        if (!in_array($col, $data['header'], true)) {
            $findings[] = ['row' => 'header', 'column' => $col, 'value' => 'MISSING COLUMN'];
        }
    }
    if ($findings !== []) {
        return $findings;
    }
    foreach ($data['rows'] as $i => $row) {
        $parts = [];
        $allEmpty = true;
        foreach ($columns as $col) {
            $value = trim($row[$col] ?? '');
            if ($value !== '') {
                $allEmpty = false;
            }
            $parts[] = $value;
        }
        if ($allEmpty) {
            continue;
        }
        if (!isset($refKeys[implode("\x1f", $parts)])) {
            $findings[] = ['row' => $i, 'column' => implode('+', $columns), 'value' => implode('+', $parts)];
        }
    }

    return $findings;
}

/**
 * Build the set of reference tuple-keys from a ref file's columns (positional).
 *
 * @param list<string> $refColumns
 * @return array<string,bool>
 */
function validate_ref_tuples(string $refFile, array $refColumns): array
{
    $ref = validate_read_csv($refFile);
    foreach ($refColumns as $col) {
        if (!in_array($col, $ref['header'], true)) {
            throw new RuntimeException("validate refs --composite: ref-file has no column '{$col}'");
        }
    }
    $keys = [];
    foreach ($ref['rows'] as $row) {
        $parts = array_map(static fn (string $c): string => trim($row[$c] ?? ''), $refColumns);
        $keys[implode("\x1f", $parts)] = true;
    }

    return $keys;
}

/**
 * required — cells in the given columns must be non-empty.
 * A missing column is itself a finding (value 'MISSING COLUMN').
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @param list<string> $columns
 * @return list<array{row:int|string,column:string}> blank/missing cells
 */
function validate_required(array $data, array $columns): array
{
    $findings = [];
    foreach ($columns as $col) {
        if (!in_array($col, $data['header'], true)) {
            $findings[] = ['row' => 'header', 'column' => $col];
            continue;
        }
        foreach ($data['rows'] as $i => $row) {
            if (($row[$col] ?? '') === '') {
                $findings[] = ['row' => $i, 'column' => $col];
            }
        }
    }

    return $findings;
}

/**
 * unique — values in a column must not repeat. Empty cells are ignored (many
 * optional columns are legitimately blank). Concept-free: the caller picks the
 * column (e.g. `url.<locale>` after a prefix rewrite — duplicates fail import).
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @return list<array{value:string,rows:list<int>}> duplicated values with their row indexes
 */
function validate_unique(array $data, string $column): array
{
    if (!in_array($column, $data['header'], true)) {
        return [['value' => 'MISSING COLUMN', 'rows' => []]];
    }
    $seen = [];
    foreach ($data['rows'] as $i => $row) {
        $value = $row[$column] ?? '';
        if ($value === '') {
            continue;
        }
        $seen[$value][] = $i;
    }
    $findings = [];
    foreach ($seen as $value => $rows) {
        if (count($rows) > 1) {
            $findings[] = ['value' => (string) $value, 'rows' => $rows];
        }
    }

    return $findings;
}

/**
 * Expand path arguments to a flat list of regular files: a **directory is
 * recursed** (every regular file under it), a file is kept as-is. A path that
 * is neither a file nor a directory (missing/unreadable) is collected in
 * `unreadable` so the caller reports it — never silently skipped.
 *
 * @param list<string> $paths
 * @return array{files: list<string>, unreadable: list<string>}
 */
function validate_expand_paths(array $paths): array
{
    $files = [];
    $unreadable = [];
    foreach ($paths as $path) {
        if (is_dir($path)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $entry) {
                if ($entry->isFile()) {
                    $files[] = $entry->getPathname();
                }
            }
            continue;
        }
        if (is_file($path)) {
            $files[] = $path;
            continue;
        }
        $unreadable[] = $path;
    }

    return ['files' => $files, 'unreadable' => $unreadable];
}

/**
 * absent — none of $strings may appear in any of the given paths.
 *
 * @param list<string> $paths
 * @param list<string> $strings
 * @return list<array{file:string,line:int,string:string}> hits
 */
function validate_absent(array $paths, array $strings): array
{
    $expanded = validate_expand_paths($paths);
    $findings = [];
    foreach ($expanded['unreadable'] as $path) {
        $findings[] = ['file' => $path, 'line' => 0, 'string' => 'CANNOT READ FILE'];
    }
    foreach ($expanded['files'] as $file) {
        $handle = is_file($file) ? @fopen($file, 'rb') : false;
        if ($handle === false) {
            $findings[] = ['file' => $file, 'line' => 0, 'string' => 'CANNOT READ FILE'];
            continue;
        }
        $lineNo = 0;
        while (($line = fgets($handle)) !== false) {
            $lineNo++;
            foreach ($strings as $needle) {
                if ($needle !== '' && str_contains($line, $needle)) {
                    $findings[] = ['file' => $file, 'line' => $lineNo, 'string' => $needle];
                }
            }
        }
        fclose($handle);
    }

    return $findings;
}

/**
 * paths — extract every `source:` value from an import-config YAML and check
 * the referenced file exists (relative to $baseDir). This is the only YAML we
 * read, and only this one key — a targeted extraction, not a YAML parser.
 *
 * @return list<array{source:string}> missing sources
 */
function validate_paths(string $ymlPath, string $baseDir): array
{
    $content = @file_get_contents($ymlPath);
    if ($content === false) {
        return [['source' => "CANNOT READ {$ymlPath}"]];
    }

    $findings = [];
    foreach (explode("\n", $content) as $line) {
        // Match `source: value` or `- source: value`, ignoring leading indent.
        if (preg_match('/^\s*-?\s*source:\s*(.+?)\s*$/', $line, $m) === 1) {
            $source = validate_yaml_scalar($m[1]);
            if ($source === '') {
                continue;
            }
            $full = $source[0] === '/' ? $source : rtrim($baseDir, '/') . '/' . $source;
            if (!is_file($full) && !(str_starts_with($source, 'vendor/') && !is_dir(rtrim($baseDir, '/') . '/vendor'))) {
                $findings[] = ['source' => $source];
            }
        }
    }

    return $findings;
}

/**
 * product-refs — for a list of CSV files, scan every discovered product-ref
 * column and collect the orphan tokens (values not in the kept set). Returns
 * both the orphan findings and a per-(file,column) summary so a caller can spot
 * a wholly-orphan column (a mis-classified non-product column) and exclude it.
 *
 * @param list<string> $files
 * @param array<string,bool> $kept union kept-set of valid product tokens
 * @param list<string> $patterns product-ref column header names
 * @param list<string> $excludeColumns column names never treated as product-refs
 * @return array{findings: list<array{file:string,column:string,row:int,value:string}>, columns: list<array{file:string,column:string,list:bool,totalTokens:int,orphanTokens:int}>}
 */
function validate_product_refs(array $files, array $kept, array $patterns, string $listSuffix, array $excludeColumns): array
{
    $patternSet = array_fill_keys($patterns, true);
    $excludeSet = array_fill_keys($excludeColumns, true);
    $findings = [];
    $columns = [];
    foreach ($files as $file) {
        $scan = validate_scan_file($file, $kept, $patternSet, $listSuffix, $excludeSet);
        $findings = array_merge($findings, $scan['findings']);
        $columns = array_merge($columns, $scan['columns']);
    }

    return ['findings' => $findings, 'columns' => $columns];
}

/**
 * Scan one CSV: discover its product-ref columns and check each one.
 *
 * @param array<string,bool> $kept
 * @param array<string,bool> $patternSet
 * @param array<string,bool> $excludeSet
 * @return array{findings: list<array{file:string,column:string,row:int,value:string}>, columns: list<array{file:string,column:string,list:bool,totalTokens:int,orphanTokens:int}>}
 */
function validate_scan_file(string $file, array $kept, array $patternSet, string $listSuffix, array $excludeSet): array
{
    $data = validate_read_csv($file);
    $findings = [];
    $columns = [];
    foreach ($data['header'] as $column) {
        if (!validate_is_product_ref_column($column, $patternSet, $listSuffix, $excludeSet)) {
            continue;
        }
        $scan = validate_scan_column($file, $column, $data['rows'], $kept, $listSuffix);
        $findings = array_merge($findings, $scan['findings']);
        $columns[] = $scan['summary'];
    }

    return ['findings' => $findings, 'columns' => $columns];
}

/**
 * Scan one product-ref column across all rows; count tokens and collect orphans.
 *
 * @param list<array<string,string>> $rows
 * @param array<string,bool> $kept
 * @return array{findings: list<array{file:string,column:string,row:int,value:string}>, summary: array{file:string,column:string,list:bool,totalTokens:int,orphanTokens:int}}
 */
function validate_scan_column(string $file, string $column, array $rows, array $kept, string $listSuffix): array
{
    $isList = $listSuffix !== '' && str_ends_with($column, $listSuffix);
    $findings = [];
    $totalTokens = 0;
    $orphanTokens = 0;
    foreach ($rows as $i => $row) {
        foreach (validate_column_tokens($row[$column] ?? '', $isList) as $token) {
            $totalTokens++;
            if (isset($kept[$token])) {
                continue;
            }
            $orphanTokens++;
            $findings[] = ['file' => $file, 'column' => $column, 'row' => $i, 'value' => $token];
        }
    }

    return [
        'findings' => $findings,
        'summary' => ['file' => $file, 'column' => $column, 'list' => $isList, 'totalTokens' => $totalTokens, 'orphanTokens' => $orphanTokens],
    ];
}

/**
 * A header is a product-ref column when it is in the pattern set, carries
 * `sku` as an underscore-delimited token (covers `sku_concrete`,
 * `abstract_product_sku`, `alternative_product_concrete_sku`, ...), or ends
 * with the list-suffix — unless its exact name is excluded.
 *
 * @param array<string,bool> $patternSet
 * @param array<string,bool> $excludeSet
 */
function validate_is_product_ref_column(string $column, array $patternSet, string $listSuffix, array $excludeSet): bool
{
    if (isset($excludeSet[$column])) {
        return false;
    }
    if (isset($patternSet[$column])) {
        return true;
    }
    if (in_array('sku', explode('_', $column), true)) {
        return true;
    }

    return $listSuffix !== '' && str_ends_with($column, $listSuffix);
}

/**
 * Split a cell into non-empty trimmed tokens. A list column is comma-separated;
 * any other column is a single token.
 *
 * @return list<string>
 */
function validate_column_tokens(string $cell, bool $isList): array
{
    $raw = $isList ? explode(',', $cell) : [$cell];
    $tokens = [];
    foreach ($raw as $value) {
        $value = trim($value);
        if ($value !== '') {
            $tokens[] = $value;
        }
    }

    return $tokens;
}

/**
 * Build the union kept-set from --keep-from CSVs and inline --keep-in tokens.
 * An unreadable file or a missing column throws — never a silent empty keep-set,
 * which would flag every token as an orphan.
 *
 * @param list<string> $keepFrom each "<file>:<column>" (split on the last ':')
 * @param list<string> $keepIn extra inline tokens
 * @return array<string,bool>
 */
function validate_build_kept_set(array $keepFrom, array $keepIn): array
{
    $kept = [];
    foreach ($keepFrom as $spec) {
        $kept = validate_collect_keep_from($spec, $kept);
    }
    foreach ($keepIn as $token) {
        $token = trim($token);
        if ($token !== '') {
            $kept[$token] = true;
        }
    }

    return $kept;
}

/**
 * Add the distinct non-empty values of one "<file>:<column>" spec into $kept.
 *
 * @param array<string,bool> $kept
 * @return array<string,bool>
 */
function validate_collect_keep_from(string $spec, array $kept): array
{
    $pos = strrpos($spec, ':');
    if ($pos === false || $pos === 0 || $pos === strlen($spec) - 1) {
        throw new RuntimeException(sprintf("validate product-refs --keep-from '%s' must be <file>:<column>", $spec));
    }
    $file = substr($spec, 0, $pos);
    $column = substr($spec, $pos + 1);
    $data = validate_read_csv($file);
    if (!in_array($column, $data['header'], true)) {
        throw new RuntimeException(sprintf("validate product-refs --keep-from: '%s' has no column '%s'", $file, $column));
    }
    foreach ($data['rows'] as $row) {
        $value = trim($row[$column] ?? '');
        if ($value !== '') {
            $kept[$value] = true;
        }
    }

    return $kept;
}

/**
 * Recursively find every *.csv under $dir, skipping any whose full path contains
 * an --exclude substring. Sorted for deterministic output.
 *
 * @param list<string> $excludes
 * @return list<string>
 */
function validate_discover_csvs(string $dir, array $excludes): array
{
    if (!is_dir($dir)) {
        throw new RuntimeException(sprintf("validate product-refs: '%s' is not a directory", $dir));
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $files = [];
    foreach ($iterator as $entry) {
        if (!$entry->isFile() || strtolower($entry->getExtension()) !== 'csv') {
            continue;
        }
        $path = $entry->getPathname();
        if (validate_path_excluded($path, $excludes)) {
            continue;
        }
        $files[] = $path;
    }
    sort($files);

    return $files;
}

/**
 * @param list<string> $excludes
 */
function validate_path_excluded(string $path, array $excludes): bool
{
    foreach ($excludes as $needle) {
        if ($needle !== '' && str_contains($path, $needle)) {
            return true;
        }
    }

    return false;
}

/** A plain YAML scalar value with quotes and a trailing ` # comment` removed. */
function validate_yaml_scalar(string $raw): string
{
    $value = trim($raw);
    if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
        $q = $value[0];
        $end = strpos($value, $q, 1);

        return $end === false ? trim($value, "'\" \t") : substr($value, 1, $end - 1);
    }
    $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;

    return trim($value, "'\" \t");
}

/**
 * Extract the ordered (data_entity, source) entries from an import-config YAML.
 * Targeted line extraction, not a YAML parser (same approach as validate_paths):
 * a `data_entity:` line sets the current entity; the next `source:` line pairs
 * with it. Order is preserved so the dependency-order check can use it.
 *
 * @return list<array{data_entity:string, source:string, file:string, exists:bool}>
 */
function validate_manifest_entries(string $ymlPath, string $baseDir): array
{
    $content = @file_get_contents($ymlPath);
    if ($content === false) {
        throw new RuntimeException(sprintf('validate preflight: cannot read manifest %s', $ymlPath));
    }
    // Buffer per list item and pair data_entity/source WITHIN the item, so a
    // manifest that writes `source:` before `data_entity:` (YAML does not fix key
    // order) is read correctly — pairing on the last-seen data_entity would attribute
    // the source to the previous item and report a false green.
    $entries = [];
    $curEntity = '';
    $curSource = '';
    $flush = static function () use (&$entries, &$curEntity, &$curSource, $baseDir): void {
        if ($curSource === '') {
            $curEntity = '';

            return;
        }
        $full = $curSource[0] === '/' ? $curSource : rtrim($baseDir, '/') . '/' . $curSource;
        $entries[] = ['data_entity' => $curEntity, 'source' => $curSource, 'file' => $full, 'exists' => is_file($full)];
        $curEntity = '';
        $curSource = '';
    };
    foreach (explode("\n", $content) as $line) {
        if (preg_match('/^\s*-\s/', $line) === 1) {
            $flush(); // new list item — close the previous one
        }
        if (preg_match('/^\s*-?\s*data_entity\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            $curEntity = validate_yaml_scalar($m[1]);
        }
        if (preg_match('/^\s*-?\s*source\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            $curSource = validate_yaml_scalar($m[1]);
        }
    }
    $flush();

    return $entries;
}

/**
 * A price cell is "missing" when it is empty OR literal numeric zero. The
 * demoshop mixes empty and `0`; both render as no price (a net-only store
 * with gross=0 boots green and shows no price).
 */
function validate_price_cell_missing(string $cell): bool
{
    $cell = trim($cell);

    return $cell === '' || (is_numeric($cell) && (float) $cell === 0.0);
}

/**
 * Cross-entity import dependencies: entity → the entities whose rows its importer RESOLVES BY
 * REFERENCE and that must therefore already be in the database.
 *
 * @return array<string, list<string>>
 */
function validate_import_order_table(): array
{
    return [
        'merchant-relationship' => ['merchant', 'company-business-unit'],
        'merchant-relation-to-product-list' => ['merchant-relationship', 'product-list'],
        'merchant-relationship-product-list' => ['merchant-relationship', 'product-list'],
        'product-price-merchant-relationship' => ['merchant-relationship', 'product-price'],
        'merchant-relationship-sales-order-threshold' => ['merchant-relationship'],
        'product-list-to-category' => ['product-list', 'category'],
        'product-list-category' => ['product-list', 'category'],
        'product-list-to-concrete-product' => ['product-list', 'product-concrete'],
        'product-list-product-concrete' => ['product-list', 'product-concrete'],
        'cms-slot-block' => ['cms-block', 'cms-slot'],
        'customer-address' => ['customer'],
        'merchant-product' => ['merchant', 'product-abstract'],
        'product-offer' => ['merchant'],
        'product-concrete' => ['product-abstract'],
        'product-image' => ['product-abstract'],
    ];
}

/**
 * Base-before-relation import order.
 *
 * @param list<array{data_entity:string, source:string, file:string, exists:bool}> $entries
 * @return list<array{entity:string, detail:string}>
 */
function validate_preflight_order(array $entries): array
{
    $firstIndex = [];
    foreach ($entries as $i => $entry) {
        $name = $entry['data_entity'];
        if ($name !== '' && !isset($firstIndex[$name])) {
            $firstIndex[$name] = $i;
        }
    }
    $violations = [];
    foreach ($firstIndex as $name => $idx) {
        if (!str_ends_with($name, '-store') || $name === 'store') {
            continue;
        }
        $base = substr($name, 0, -strlen('-store'));
        if ($base !== '' && isset($firstIndex[$base]) && $firstIndex[$base] > $idx) {
            $violations[] = ['entity' => $name, 'detail' => sprintf("base '%s' is imported AFTER '%s' — it must come before", $base, $name)];
        }
        if (isset($firstIndex['store']) && $firstIndex['store'] > $idx) {
            $violations[] = ['entity' => $name, 'detail' => sprintf("'store' is imported AFTER '%s' — store definitions must precede every *-store relation", $name)];
        }
    }

    // The store-DEFINITION group must be complete before the catalog begins.
    // Checked on the last occurrence of each definition entity: a 3rd store's
    // locale-store entry appended after the catalog still has the entity's first
    // occurrence at the top, so a first-occurrence check passes it and the store
    // boots silently empty.
    $lastIndex = [];
    foreach ($entries as $i => $entry) {
        if ($entry['data_entity'] !== '') {
            $lastIndex[$entry['data_entity']] = $i;
        }
    }
    $catalogFirst = null;
    foreach ($firstIndex as $name => $idx) {
        if (preg_match('/^(product|category)/', $name) === 1 && ($catalogFirst === null || $idx < $catalogFirst)) {
            $catalogFirst = $idx;
        }
    }
    if ($catalogFirst !== null) {
        foreach (['store', 'locale-store', 'currency-store', 'country-store', 'default-locale-store', 'store-context'] as $def) {
            if (isset($lastIndex[$def]) && $lastIndex[$def] > $catalogFirst) {
                $violations[] = ['entity' => $def, 'detail' => sprintf("a '%s' entry is imported AFTER the catalog begins — every store-definition entry must precede the first product/category entity (a late store's locale-store = a silently empty store, green boot)", $def)];
            }
        }
    }

    foreach (validate_import_order_table() as $entity => $dependsOn) {
        if (!isset($firstIndex[$entity])) {
            continue;
        }
        foreach ($dependsOn as $dependency) {
            if (!isset($lastIndex[$dependency]) || $lastIndex[$dependency] < $firstIndex[$entity]) {
                continue;
            }
            $violations[] = ['entity' => $entity, 'detail' => sprintf(
                "'%s' (action #%d) depends on '%s' but that is imported at action #%d — the importer resolves the reference against the database and aborts (\"Could not find … by reference\"), costing a full reset",
                $entity,
                $firstIndex[$entity] + 1,
                $dependency,
                $lastIndex[$dependency] + 1,
            )];
        }
    }

    return $violations;
}

/**
 * preflight — one driver over an import-config manifest that auto-discovers the boot-critical
 * invariants and checks them, so the caller never enumerates files by hand.
 *
 * @return array{sourcesChecked:int, unreadableSources:list<string>, urlDuplicates:list<array{file:string,column:string,value:string,rows:int}>, searchableBlanks:list<array{file:string,column:string,blanks:int}>, priceMissing:list<array{file:string,column:string,missing:int}>, orderViolations:list<array{entity:string,detail:string}>}
 */
function validate_preflight(string $ymlPath, string $baseDir, array $projectLocales = [], array $knownStores = []): array
{
    $entries = validate_manifest_entries($ymlPath, $baseDir);
    $unreadable = [];
    $urlSeen = [];
    $urlDuplicates = [];
    $searchableBlanks = [];
    $priceMissing = [];
    $priceNetWarnings = [];
    $foreignLocaleColumns = [];
    $foreignLocaleRows = [];
    $localeSet = array_fill_keys($projectLocales, true);
    $shapeWarnings = [];
    $entityNames = [];
    foreach ($entries as $e) {
        if ($e['data_entity'] !== '') {
            $entityNames[$e['data_entity']] = true;
        }
    }
    $taxSetNames = validate_preflight_tax_set($entries);
    $loaded = [];
    foreach ($entries as $entry) {
        if (!$entry['exists']) {
            if (!validate_is_vendor_source($entry['file'], $baseDir)) {
                $unreadable[] = $entry['source'];
            }
            continue;
        }
        if (strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) !== 'csv') {
            continue;
        }
        $data = validate_read_csv($entry['file']);
        $loaded[$entry['file']] = $data;
        if (validate_is_vendor_source($entry['file'], $baseDir)) {
            continue;
        }
        // A navigation node's url is a link target, not a spy_url resource —
        // the same category URL legitimately appears in the main and footer
        // menus (the shipped demo carries such repeats). Flagging them would be
        // false positives, so exempt these sources.
        $isNavigationNode = str_starts_with($entry['data_entity'], 'navigation-node')
            || str_contains(strtolower(basename($entry['file'])), 'navigation_node');
        foreach ($data['header'] as $column) {
            if ($localeSet !== [] && preg_match('/\.([a-z]{2}_[A-Z]{2})$/', $column, $lm) === 1 && !isset($localeSet[$lm[1]])) {
                $foreignLocaleColumns[] = ['file' => $entry['file'], 'column' => $column, 'locale' => $lm[1]];
            }
            if (str_starts_with($column, 'url.')) {
                if ($isNavigationNode) {
                    continue;
                }
                // spy_url is unique across entities, so accumulate per column
                // family over all sources — a product URL colliding with a
                // category or merchant URL is the real constraint a per-file
                // check silently misses.
                foreach ($data['rows'] as $row) {
                    $value = trim($row[$column] ?? '');
                    if ($value === '') {
                        continue;
                    }
                    $urlSeen[$column][$value]['rows'] = ($urlSeen[$column][$value]['rows'] ?? 0) + 1;
                    $urlSeen[$column][$value]['files'][$entry['file']] = true;
                }
                continue;
            }
            if (str_starts_with($column, 'is_searchable.')) {
                $blanks = 0;
                foreach (validate_required($data, [$column]) as $finding) {
                    if ($finding['row'] !== 'header') {
                        $blanks++;
                    }
                }
                if ($blanks > 0) {
                    $searchableBlanks[] = ['file' => $entry['file'], 'column' => $column, 'blanks' => $blanks];
                }
                continue;
            }
        }
        // Price completeness — row-wise and gross-mode aware. Shipment prices are
        // legitimately free (net-empty / gross-0 = free collection), so the
        // empty-or-0 rule is a product-price rule. A missing gross is the hard
        // failure (gross=0 leaves a gross-mode store without a price); a missing net
        // beside a present gross is how the shipped gross-mode stores legitimately
        // look (those rows boot green), so it is a warning, not a gating problem —
        // except in a net-only file, where the net is the only price.
        $hasGross = in_array('value_gross', $data['header'], true);
        $hasNet = in_array('value_net', $data['header'], true);
        if (($hasGross || $hasNet) && !str_contains(strtolower(basename($entry['file'])), 'shipment')) {
            $grossMissing = 0;
            $netOnlyMissing = 0;
            $netBesideGross = 0;
            foreach ($data['rows'] as $row) {
                $grossMiss = $hasGross && validate_price_cell_missing($row['value_gross'] ?? '');
                $netMiss = $hasNet && validate_price_cell_missing($row['value_net'] ?? '');
                if ($grossMiss) {
                    $grossMissing++;
                } elseif (!$hasGross && $netMiss) {
                    $netOnlyMissing++;
                } elseif ($netMiss) {
                    $netBesideGross++;
                }
            }
            if ($grossMissing > 0) {
                $priceMissing[] = ['file' => $entry['file'], 'column' => 'value_gross', 'missing' => $grossMissing];
            }
            if ($netOnlyMissing > 0) {
                $priceMissing[] = ['file' => $entry['file'], 'column' => 'value_net', 'missing' => $netOnlyMissing];
            }
            if ($netBesideGross > 0) {
                $priceNetWarnings[] = ['file' => $entry['file'], 'column' => 'value_net', 'missing' => $netBesideGross, 'note' => 'net empty/0 beside a present gross — legitimate on a gross-mode store; act only if this store sells net'];
            }
        }
        $shapeWarnings = array_merge($shapeWarnings, validate_preflight_shape($entry, $data, $taxSetNames));
        if ($localeSet !== [] && in_array('locale', $data['header'], true)) {
            // The en_US glossary is the Zed-side fallback layer (TRANSLATION_ZED_FALLBACK_LOCALES
            // maps every project locale to en_US), imported whether or not a store serves en_US —
            // its rows are not a foreign locale. Other files' en_US rows still are.
            $isGlossary = $entry['data_entity'] === 'glossary' || str_starts_with(strtolower(basename($entry['file'])), 'glossary');
            $seenLoc = [];
            foreach ($data['rows'] as $row) {
                $loc = trim($row['locale'] ?? '');
                if ($isGlossary && $loc === validate_glossary_fallback_locale()) {
                    continue;
                }
                if ($loc !== '' && !isset($localeSet[$loc]) && !isset($seenLoc[$loc])) {
                    $seenLoc[$loc] = true;
                    $foreignLocaleRows[] = ['file' => $entry['file'], 'locale' => $loc];
                }
            }
        }
    }
    $shapeWarnings = array_merge($shapeWarnings, validate_preflight_manifest_shape($entityNames));
    foreach ($urlSeen as $column => $values) {
        foreach ($values as $value => $info) {
            if ($info['rows'] > 1) {
                $urlDuplicates[] = ['files' => implode(' + ', array_keys($info['files'])), 'column' => $column, 'value' => (string) $value, 'rows' => $info['rows']];
            }
        }
    }

    return array_merge([
        'sourcesChecked' => count($entries),
        'unreadableSources' => $unreadable,
        'urlDuplicates' => $urlDuplicates,
        'searchableBlanks' => $searchableBlanks,
        'priceMissing' => $priceMissing,
        'priceNetWarnings' => $priceNetWarnings,
        'foreignLocaleColumns' => $foreignLocaleColumns,
        'foreignLocaleRows' => $foreignLocaleRows,
        'shapeWarnings' => $shapeWarnings,
        'orderViolations' => validate_preflight_order($entries),
    ], validate_preflight_invariants($entries, $baseDir, $loaded, $knownStores));
}

/** The glossary locale every project imports as the translator fallback, store locale or not. */
function validate_glossary_fallback_locale(): string
{
    return 'en_US';
}

/**
 * Discount clauses on `shipment-method` / `shipment-carrier` whose value is not a numeric id.
 * Both decision rules (and their collector twins) compare the id (`queryStringCompare(...,
 * (string) $idShipmentMethod)`), so `shipment-method = 'DHL Standard'` imports, passes every
 * other check and never matches.
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @return list<array<string,string>>
 */
function validate_discount_shipment_clauses(string $file, array $data): array
{
    $out = [];
    $keyCol = in_array('discount_key', $data['header'], true) ? 'discount_key' : null;
    foreach (['decision_rule_query_string', 'collector_query_string'] as $col) {
        if (!in_array($col, $data['header'], true)) {
            continue;
        }
        foreach ($data['rows'] as $i => $row) {
            $query = (string) ($row[$col] ?? '');
            if (preg_match_all('~\b(shipment-method|shipment-carrier)\s*(?:!=|=|is\s+not\s+in|is\s+in)\s*([\'"])(.*?)\2~i', $query, $m, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($m as $clause) {
                foreach (explode(';', $clause[3]) as $value) {
                    $value = trim($value);
                    if ($value !== '' && preg_match('/^\d+$/', $value) !== 1) {
                        $out[] = ['file' => $file, 'discount' => $keyCol !== null ? trim($row[$keyCol] ?? '') : 'row ' . ($i + 1), 'column' => $col, 'clause' => $clause[0], 'value' => $value,
                            'hint' => strtolower($clause[1]) . ' compares the numeric id (spy_shipment_' . (strtolower($clause[1]) === 'shipment-method' ? 'method.id_shipment_method' : 'carrier.id_shipment_carrier') . '), never the name — the rule imports and never applies'];
                    }
                }
            }
        }
    }

    return $out;
}

/**
 * Invariants the skills state that no other check covers.
 *
 * @param list<array{data_entity:string, source:string, file:string, exists:bool}> $entries
 * @param array<string, array{header: list<string>, rows: list<array<string,string>>}> $loaded CSV data keyed by file
 * @param list<string> $knownStores stores declared by OTHER manifests of the same boot (the gate passes the union)
 * @return array<string, list<array<string,mixed>>>
 */
function validate_preflight_invariants(array $entries, string $baseDir, array $loaded, array $knownStores = []): array
{
    $headerOnly = [];
    $glossaryMulti = [];
    $duplicateEntity = [];
    $storeDirMismatch = [];
    $searchOverlap = [];
    $templateUnknown = [];
    $rootNotInMenu = [];
    $approvalMissing = [];
    $priceNonInteger = [];
    $embeddedMissing = [];
    $undeclaredStore = [];
    $countryMismatch = [];
    $countryUnknown = [];
    $lineEndings = [];
    $discountShipmentByName = [];
    $categoryParents = [];
    $categoryStoreRows = [];
    $categoryStoreFiles = [];

    $byEntity = [];
    $stores = array_fill_keys($knownStores, true);
    $templates = [];
    $abstractSkus = [];
    $approvalSkus = [];
    $approvalFiles = [];
    $searchMapKeys = [];
    $searchAttrKeys = [];
    foreach ($entries as $entry) {
        if (!$entry['exists'] || !isset($loaded[$entry['file']])) {
            continue;
        }
        $data = $loaded[$entry['file']];
        $entity = $entry['data_entity'];
        $base = strtolower(basename($entry['file']));
        if (!validate_is_vendor_source($entry['file'], $baseDir)) {
            $byEntity[$entity][] = $entry['file'];
        }
        if (($entity === 'store' || $base === 'store.csv') && in_array('name', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $v = trim($row['name'] ?? '');
                if ($v !== '') {
                    $stores[$v] = true;
                }
            }
        }
        if (($entity === 'category-template' || $base === 'category_template.csv') && in_array('template_name', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $v = trim($row['template_name'] ?? '');
                if ($v !== '') {
                    $templates[$v] = true;
                }
            }
        }
        if ($entity === 'product-abstract' && in_array('abstract_sku', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $v = trim($row['abstract_sku'] ?? '');
                if ($v !== '') {
                    $abstractSkus[$v] = true;
                }
            }
        }
        if (str_contains($entity, 'approval') || str_contains($base, 'approval_status')) {
            $col = in_array('sku', $data['header'], true) ? 'sku' : (in_array('abstract_sku', $data['header'], true) ? 'abstract_sku' : null);
            if ($col !== null) {
                $approvalFiles[] = $entry['file'];
                foreach ($data['rows'] as $row) {
                    $v = trim($row[$col] ?? '');
                    if ($v !== '') {
                        $approvalSkus[$v] = true;
                    }
                }
            }
        }
        if (($entity === 'product-search-attribute-map' || $base === 'product_search_attribute_map.csv') && in_array('attribute_key', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $v = trim($row['attribute_key'] ?? '');
                if ($v !== '') {
                    $searchMapKeys[$v] = $entry['file'];
                }
            }
        }
        if (($entity === 'product-search-attribute' || $base === 'product_search_attribute.csv') && in_array('key', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $v = trim($row['key'] ?? '');
                if ($v !== '') {
                    $searchAttrKeys[$v] = $entry['file'];
                }
            }
        }
    }

    $storeCols = ['store' => false, 'store_name' => false, 'included_store_names' => true];
    $moneyCols = ['value_gross', 'value_net', 'value_cost', 'amount', 'threshold'];
    foreach ($entries as $entry) {
        if (!$entry['exists'] || !isset($loaded[$entry['file']])) {
            continue;
        }
        $data = $loaded[$entry['file']];
        $entity = $entry['data_entity'];
        $base = strtolower(basename($entry['file']));
        $isVendor = validate_is_vendor_source($entry['file'], $baseDir);
        if (!$isVendor) {
            $raw = @file_get_contents($entry['file'], false, null, 0, 1 << 20);
            $crlf = $raw === false ? 0 : substr_count($raw, "\r\n");
            if ($crlf > 0) {
                $lineEndings[] = ['file' => $entry['file'], 'crlfLines' => $crlf];
            }
        }
        if (!$isVendor && $data['rows'] === []) {
            $headerOnly[] = ['file' => $entry['file'], 'entity' => $entity];
        }
        if (!$isVendor && $entity === 'glossary' && in_array('locale', $data['header'], true)) {
            $locs = [];
            foreach ($data['rows'] as $row) {
                $v = trim($row['locale'] ?? '');
                if ($v !== '') {
                    $locs[$v] = true;
                }
            }
            if (count($locs) > 1) {
                $l = array_keys($locs);
                sort($l);
                $glossaryMulti[] = ['file' => $entry['file'], 'locales' => $l];
            }
        }
        $rel = validate_relative_path($entry['file'], $baseDir);
        $expectedStore = null;
        if ($isVendor) {
            $rel = '';
        }
        foreach (explode('/', dirname($rel)) as $segment) {
            if (isset($stores[$segment])) {
                $expectedStore = $segment;
            }
        }
        if ($expectedStore !== null) {
            foreach ($storeCols as $col => $isList) {
                if (!in_array($col, $data['header'], true)) {
                    continue;
                }
                $found = [];
                $bad = 0;
                foreach ($data['rows'] as $row) {
                    $cell = trim($row[$col] ?? '');
                    if ($cell === '') {
                        continue;
                    }
                    $values = $isList ? array_map('trim', explode(',', $cell)) : [$cell];
                    $rowBad = false;
                    foreach ($values as $v) {
                        if ($v !== '' && $v !== $expectedStore) {
                            $found[$v] = true;
                            $rowBad = true;
                        }
                    }
                    if ($rowBad) {
                        $bad++;
                    }
                }
                if ($bad > 0) {
                    $f = array_keys($found);
                    sort($f);
                    $storeDirMismatch[] = ['file' => $entry['file'], 'column' => $col, 'expected' => $expectedStore, 'found' => $f, 'rows' => $bad];
                }
            }
        }
        if ($stores !== []) {
            foreach (['store' => false, 'store_name' => false, 'included_store_names' => true, 'excluded_store_names' => true] as $col => $isList) {
                if (!in_array($col, $data['header'], true) || ($entity === 'store' || $base === 'store.csv')) {
                    continue;
                }
                $unknown = [];
                foreach ($data['rows'] as $row) {
                    $cell = trim($row[$col] ?? '');
                    if ($cell === '') {
                        continue;
                    }
                    foreach ($isList ? array_map('trim', explode(',', $cell)) : [$cell] as $v) {
                        if ($v !== '' && !isset($stores[$v])) {
                            $unknown[$v] = ($unknown[$v] ?? 0) + 1;
                        }
                    }
                }
                if ($unknown !== []) {
                    ksort($unknown);
                    $undeclaredStore[] = ['file' => $entry['file'], 'column' => $col, 'values' => array_keys($unknown), 'rows' => array_sum($unknown)];
                }
            }
            if ($entity !== 'store' && $base !== 'store.csv') {
                $undeclaredStore = array_merge($undeclaredStore, validate_json_store_refs($entry['file'], $data, $stores));
            }
        }
        if (!$isVendor) {
            $pairs = validate_country_pairs($entry['file'], $data);
            $countryMismatch = array_merge($countryMismatch, $pairs['mismatch']);
            $countryUnknown = array_merge($countryUnknown, $pairs['unknown']);
        }
        if (!$isVendor && $templates !== [] && ($entity === 'category' || $base === 'category.csv') && in_array('template_name', $data['header'], true)) {
            $seen = [];
            foreach ($data['rows'] as $row) {
                $v = trim($row['template_name'] ?? '');
                if ($v !== '' && !isset($templates[$v])) {
                    $seen[$v] = ($seen[$v] ?? 0) + 1;
                }
            }
            foreach ($seen as $tpl => $n) {
                $templateUnknown[] = ['file' => $entry['file'], 'template' => (string) $tpl, 'rows' => $n];
            }
        }
        if (!$isVendor) {
            $discountShipmentByName = array_merge($discountShipmentByName, validate_discount_shipment_clauses($entry['file'], $data));
        }
        if (!$isVendor && ($entity === 'category' || $base === 'category.csv') && in_array('category_key', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $k = trim($row['category_key'] ?? '');
                if ($k !== '') {
                    $categoryParents[$k] = trim($row['parent_category_key'] ?? '');
                }
            }
        }
        if (!$isVendor && ($entity === 'category-store' || $base === 'category_store.csv') && in_array('category_key', $data['header'], true)) {
            $categoryStoreFiles[] = $entry['file'];
            foreach ($data['rows'] as $row) {
                $k = trim($row['category_key'] ?? '');
                if ($k === '') {
                    continue;
                }
                // Both lists empty = "take the parent's stores" (CategoryStoreWriteStep falls back to
                // the parent relation) — an explicit row for every store the parent has.
                if (trim((string) ($row['included_store_names'] ?? '')) === '' && trim((string) ($row['excluded_store_names'] ?? '')) === '') {
                    $categoryStoreRows[$k]['inherit'] = true;
                }
                foreach (['included_store_names' => 'in', 'excluded_store_names' => 'out'] as $col => $side) {
                    foreach (array_map('trim', explode(',', (string) ($row[$col] ?? ''))) as $st) {
                        if ($st !== '') {
                            $categoryStoreRows[$k][$side][$st] = true;
                        }
                    }
                }
            }
        }
        if (!$isVendor && ($entity === 'category' || $base === 'category.csv') && in_array('is_in_menu', $data['header'], true)) {
            foreach ($data['rows'] as $row) {
                $isRoot = trim($row['parent_category_key'] ?? '') === '' || trim($row['is_root'] ?? '') === '1';
                if ($isRoot && trim($row['is_in_menu'] ?? '') !== '1') {
                    $rootNotInMenu[] = ['file' => $entry['file'], 'key' => trim($row['category_key'] ?? ''), 'is_in_menu' => trim($row['is_in_menu'] ?? '')];
                }
            }
        }
        foreach ($isVendor ? [] : $moneyCols as $col) {
            if (!in_array($col, $data['header'], true)) {
                continue;
            }
            $bad = 0;
            $sample = [];
            foreach ($data['rows'] as $row) {
                $cell = trim($row[$col] ?? '');
                if ($cell !== '' && preg_match('/^-?\d+$/', $cell) !== 1) {
                    $bad++;
                    if (count($sample) < 3) {
                        $sample[] = $cell;
                    }
                }
            }
            if ($bad > 0) {
                $priceNonInteger[] = ['file' => $entry['file'], 'column' => $col, 'rows' => $bad, 'sample' => $sample];
            }
        }
        foreach ($isVendor ? [] : validate_embedded_paths($data) as $column => $paths) {
            foreach ($paths as $path) {
                if (validate_resolve_embedded($path, $baseDir, dirname($entry['file'])) === null) {
                    $embeddedMissing[] = ['file' => $entry['file'], 'column' => $column, 'path' => $path];
                }
            }
        }
    }

    foreach ($byEntity as $entity => $files) {
        if (count($files) < 2) {
            continue;
        }
        $byDir = [];
        foreach ($files as $file) {
            $stem = pathinfo($file, PATHINFO_FILENAME);
            // `glossary.de_DE` and `glossary-de_DE` name a locale as `glossary_de_DE` does.
            $tokens = explode('_', str_replace(['-', '.'], '_', $stem));
            $scoped = false;
            foreach ($tokens as $i => $tok) {
                if (isset($stores[$tok]) || (isset($tokens[$i + 1]) && preg_match('/^[a-z]{2}$/', $tok) === 1 && preg_match('/^[A-Z]{2}$/', $tokens[$i + 1]) === 1)) {
                    $scoped = true;
                    break;
                }
            }
            if (!$scoped) {
                $byDir[dirname($file)][] = basename($file);
            }
        }
        foreach ($byDir as $dir => $names) {
            if (count($names) > 1) {
                sort($names);
                $duplicateEntity[] = ['entity' => (string) $entity, 'directory' => $dir, 'sources' => $names];
            }
        }
    }
    // category-store propagates the root's stores to its children only when the root relation is
    // FIRST created (CategoryStoreUpdater: no store diff → return before the children update), so
    // a category added on a later import gets no spy_category_store row unless it carries its own.
    // Root-only rows (the shipped shape) are fine on a fresh import; once a store's rows name any
    // non-root category, every category must be stated for that store (included or excluded).
    $categoryStoreIncomplete = [];
    $explicitStores = [];
    foreach ($categoryStoreRows as $k => $sides) {
        if (($categoryParents[$k] ?? '') !== '') {
            foreach (array_keys($sides['in'] ?? []) as $st) {
                $explicitStores[$st] = true;
            }
        }
    }
    foreach (array_keys($explicitStores) as $st) {
        $missing = [];
        foreach ($categoryParents as $k => $parent) {
            if ($parent !== '' && !isset($categoryStoreRows[$k]['inherit']) && !isset($categoryStoreRows[$k]['in'][$st]) && !isset($categoryStoreRows[$k]['out'][$st])) {
                $missing[] = (string) $k;
            }
        }
        if ($missing !== []) {
            sort($missing);
            $categoryStoreIncomplete[] = ['store' => (string) $st, 'files' => implode(' + ', $categoryStoreFiles), 'missing' => count($missing), 'sample' => array_slice($missing, 0, 8),
                'hint' => 'these categories rely on the root\'s first-import propagation; one added after the first import gets no store row and its page shows 0 products — add a category_store row per category for this store'];
        }
    }
    foreach (array_intersect_key($searchMapKeys, $searchAttrKeys) as $key => $mapFile) {
        $searchOverlap[] = ['key' => (string) $key, 'files' => [$mapFile, $searchAttrKeys[$key]]];
    }
    if ($approvalFiles !== [] && $abstractSkus !== []) {
        $missing = array_keys(array_diff_key($abstractSkus, $approvalSkus));
        if ($missing !== []) {
            sort($missing);
            $approvalMissing[] = ['file' => implode(' + ', $approvalFiles), 'missing' => count($missing), 'sample' => array_slice($missing, 0, 5)];
        }
    }

    return [
        'headerOnlySources' => $headerOnly,
        'glossaryMultiLocale' => $glossaryMulti,
        'duplicateEntitySources' => $duplicateEntity,
        'storeDirMismatch' => $storeDirMismatch,
        'searchAttributeOverlap' => $searchOverlap,
        'categoryTemplateUnknown' => $templateUnknown,
        'rootCategoryNotInMenu' => $rootNotInMenu,
        'approvalStatusMissing' => $approvalMissing,
        'priceNonInteger' => $priceNonInteger,
        'embeddedPathsMissing' => $embeddedMissing,
        'undeclaredStore' => $undeclaredStore,
        'countryCodeMismatch' => $countryMismatch,
        'countryCodeUnknown' => $countryUnknown,
        'lineEndings' => $lineEndings,
        'discountShipmentByName' => $discountShipmentByName,
        'categoryStoreIncomplete' => $categoryStoreIncomplete,
    ];
}

/** The gating groups a preflight report carries (order = report order). */
function validate_preflight_groups(): array
{
    return ['unreadableSources', 'urlDuplicates', 'searchableBlanks', 'priceMissing', 'foreignLocaleColumns', 'foreignLocaleRows', 'shapeWarnings', 'orderViolations',
        'headerOnlySources', 'glossaryMultiLocale', 'duplicateEntitySources', 'storeDirMismatch', 'searchAttributeOverlap', 'categoryTemplateUnknown', 'rootCategoryNotInMenu', 'approvalStatusMissing', 'priceNonInteger', 'embeddedPathsMissing', 'undeclaredStore', 'countryCodeMismatch', 'countryCodeUnknown', 'lineEndings', 'discountShipmentByName', 'categoryStoreIncomplete'];
}

/**
 * Store names inside JSON cells (a cell that is a JSON object or array): the string values of the
 * keys `store`, `store_name`, `store_names`, `stores`, `included_store_names` and
 * `excluded_store_names`, at any depth, that the declared stores do not hold. One finding per column.
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @param array<string,bool> $stores
 * @return list<array<string,mixed>>
 */
function validate_json_store_refs(string $file, array $data, array $stores): array
{
    $out = [];
    foreach ($data['header'] as $col) {
        $unknown = [];
        $keys = [];
        foreach ($data['rows'] as $row) {
            $cell = trim((string) ($row[$col] ?? ''));
            if ($cell === '' || ($cell[0] !== '{' && $cell[0] !== '[')) {
                continue;
            }
            $decoded = json_decode($cell, true);
            if (!is_array($decoded)) {
                continue;
            }
            $found = [];
            validate_json_store_values($decoded, null, $found);
            $rowUnknown = [];
            foreach ($found as [$key, $value]) {
                if (!isset($stores[$value])) {
                    $rowUnknown[$value] = true;
                    $keys[$key] = true;
                }
            }
            foreach (array_keys($rowUnknown) as $value) {
                $unknown[$value] = ($unknown[$value] ?? 0) + 1;
            }
        }
        if ($unknown !== []) {
            ksort($unknown);
            ksort($keys);
            $out[] = ['file' => $file, 'column' => $col, 'jsonKeys' => array_map('strval', array_keys($keys)), 'values' => array_map('strval', array_keys($unknown)), 'rows' => array_sum($unknown)];
        }
    }

    return $out;
}

/**
 * Collect [key, store name] pairs from a decoded JSON value. A list key (`stores`, `*_store_names`)
 * may hold a comma list or an array of strings.
 *
 * @param list<array{0:string,1:string}> $found
 */
function validate_json_store_values(mixed $node, ?string $key, array &$found): void
{
    $storeKeys = ['store' => false, 'store_name' => false, 'store_names' => true, 'stores' => true, 'included_store_names' => true, 'excluded_store_names' => true];
    if (is_array($node)) {
        foreach ($node as $k => $child) {
            // An array item keeps its parent key ("stores": ["DE"]); an object key replaces it.
            validate_json_store_values($child, is_int($k) ? $key : (isset($storeKeys[$k]) ? $k : null), $found);
        }

        return;
    }
    if ($key === null || !is_string($node)) {
        return;
    }
    foreach ($storeKeys[$key] ? explode(',', $node) : [$node] as $value) {
        $value = trim($value);
        if ($value !== '') {
            $found[] = [$key, $value];
        }
    }
}

/**
 * ISO 3166-1 alpha-2 → alpha-3, the set the Spryker country installer writes (CLDR code mappings).
 *
 * @return array<string,string>
 */
function validate_iso_country_codes(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $table = 'ACASC ADAND AEARE AFAFG AGATG AIAIA ALALB AMARM ANANT AOAGO AQATA ARARG ASASM ATAUT AUAUS AWABW AXALA AZAZE BABIH BBBRB '
            . 'BDBGD BEBEL BFBFA BGBGR BHBHR BIBDI BJBEN BLBLM BMBMU BNBRN BOBOL BQBES BRBRA BSBHS BTBTN BVBVT BWBWA BYBLR BZBLZ CACAN '
            . 'CCCCK CDCOD CFCAF CGCOG CHCHE CICIV CKCOK CLCHL CMCMR CNCHN COCOL CPCPT CRCRI CUCUB CVCPV CWCUW CXCXR CYCYP CZCZE DEDEU '
            . 'DGDGA DJDJI DKDNK DMDMA DODOM DZDZA ECECU EEEST EGEGY EHESH ERERI ESESP ETETH EUQUU FIFIN FJFJI FKFLK FMFSM FOFRO FRFRA '
            . 'GAGAB GBGBR GDGRD GEGEO GFGUF GGGGY GHGHA GIGIB GLGRL GMGMB GNGIN GPGLP GQGNQ GRGRC GSSGS GTGTM GUGUM GWGNB GYGUY HKHKG '
            . 'HMHMD HNHND HRHRV HTHTI HUHUN IDIDN IEIRL ILISR IMIMN ININD IOIOT IQIRQ IRIRN ISISL ITITA JEJEY JMJAM JOJOR JPJPN KEKEN '
            . 'KGKGZ KHKHM KIKIR KMCOM KNKNA KPPRK KRKOR KWKWT KYCYM KZKAZ LALAO LBLBN LCLCA LILIE LKLKA LRLBR LSLSO LTLTU LULUX LVLVA '
            . 'LYLBY MAMAR MCMCO MDMDA MEMNE MFMAF MGMDG MHMHL MKMKD MLMLI MMMMR MNMNG MOMAC MPMNP MQMTQ MRMRT MSMSR MTMLT MUMUS MVMDV '
            . 'MWMWI MXMEX MYMYS MZMOZ NANAM NCNCL NENER NFNFK NGNGA NINIC NLNLD NONOR NPNPL NRNRU NUNIU NZNZL OMOMN PAPAN PEPER PFPYF '
            . 'PGPNG PHPHL PKPAK PLPOL PMSPM PNPCN PRPRI PSPSE PTPRT PWPLW PYPRY QAQAT QOQOO REREU ROROU RSSRB RURUS RWRWA SASAU SBSLB '
            . 'SCSYC SDSDN SESWE SGSGP SHSHN SISVN SJSJM SKSVK SLSLE SMSMR SNSEN SOSOM SRSUR SSSSD STSTP SVSLV SXSXM SYSYR SZSWZ TATAA '
            . 'TCTCA TDTCD TFATF TGTGO THTHA TJTJK TKTKL TLTLS TMTKM TNTUN TOTON TRTUR TTTTO TVTUV TWTWN TZTZA UAUKR UGUGA UMUMI USUSA '
            . 'UYURY UZUZB VAVAT VCVCT VEVEN VGVGB VIVIR VNVNM VUVUT WFWLF WSWSM XKXKK YEYEM YTMYT ZAZAF ZMZMB ZWZWE ZZZZZ';
        foreach (explode(' ', $table) as $pair) {
            $map[substr($pair, 0, 2)] = substr($pair, 2);
        }
    }

    return $map;
}

/**
 * iso2/iso3 column pairs in one file (`*iso2*` with the same name using `iso3`, for example
 * `country_iso2_code`/`country_iso3_code`): a row whose two codes name different countries
 * (`mismatch`), and a code the country table does not hold (`unknown`). Case is ignored.
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @return array{mismatch: list<array<string,mixed>>, unknown: list<array<string,mixed>>}
 */
function validate_country_pairs(string $file, array $data): array
{
    $codes = validate_iso_country_codes();
    $alpha3 = array_flip($codes);
    $mismatch = [];
    $unknown = [];
    foreach ($data['header'] as $col2) {
        if (stripos($col2, 'iso2') === false) {
            continue;
        }
        $col3 = (string) preg_replace('/iso2/i', 'iso3', $col2);
        if (!in_array($col3, $data['header'], true)) {
            continue;
        }
        $pairs = [];
        $bad = [$col2 => [], $col3 => []];
        foreach ($data['rows'] as $row) {
            $a2 = trim((string) ($row[$col2] ?? ''));
            $a3 = trim((string) ($row[$col3] ?? ''));
            $known2 = $a2 !== '' && isset($codes[strtoupper($a2)]);
            $known3 = $a3 !== '' && isset($alpha3[strtoupper($a3)]);
            if ($a2 !== '' && !$known2) {
                $bad[$col2][$a2] = ($bad[$col2][$a2] ?? 0) + 1;
            }
            if ($a3 !== '' && !$known3) {
                $bad[$col3][$a3] = ($bad[$col3][$a3] ?? 0) + 1;
            }
            if ($known2 && $known3 && $codes[strtoupper($a2)] !== strtoupper($a3)) {
                $sig = strtoupper($a2) . '|' . strtoupper($a3);
                $pairs[$sig] ??= ['file' => $file, 'columns' => [$col2, $col3], 'iso2' => $a2, 'iso3' => $a3, 'expectedIso3' => $codes[strtoupper($a2)], 'rows' => 0];
                $pairs[$sig]['rows']++;
            }
        }
        foreach ($pairs as $finding) {
            $mismatch[] = $finding;
        }
        foreach ($bad as $col => $values) {
            foreach ($values as $value => $n) {
                $unknown[] = ['file' => $file, 'column' => $col, 'value' => (string) $value, 'rows' => $n];
            }
        }
    }

    return ['mismatch' => $mismatch, 'unknown' => $unknown];
}

/** A source under `vendor/` is package-owned data: checked for store references only. */
function validate_is_vendor_source(string $file, string $baseDir): bool
{
    $rel = validate_relative_path($file, $baseDir);

    return str_starts_with($rel, 'vendor/') || str_contains($file, '/vendor/');
}

/** Path relative to $baseDir when it is under it, else unchanged. */
function validate_relative_path(string $file, string $baseDir): string
{
    $base = rtrim($baseDir, '/') . '/';
    $real = realpath($file);
    $realBase = realpath($baseDir);
    if ($real !== false && $realBase !== false && str_starts_with($real, rtrim($realBase, '/') . '/')) {
        return substr($real, strlen(rtrim($realBase, '/')) + 1);
    }

    return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
}

/**
 * `data/import/...` paths embedded in CSV cell values (workflow.csv `definition`, SSP file
 * assets), and file names with a known extension that contain `/` or sit in a `path`/`*_path` column.
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @return array<string, list<string>> column → unique paths
 */
function validate_embedded_paths(array $data): array
{
    $out = [];
    foreach ($data['rows'] as $row) {
        foreach ($row as $column => $cell) {
            if ($cell === '') {
                continue;
            }
            if (str_contains($cell, 'data/import/') && preg_match_all('~(?<![\w/])data/import/[^\s"\',;|<>]+~', $cell, $m) > 0) {
                foreach ($m[0] as $p) {
                    $p = rtrim($p, '.)');
                    $out[$column][$p] = true;
                }
                continue;
            }
            $trim = trim($cell);
            // A bare name (no `/`) is a path only in a path column: a glossary key such as
            // `sales_invoice.order_documents.pdf` or a `file_name` label is not a file reference.
            $pathCandidate = str_contains($trim, '/') || preg_match('~(^|[._])path$~i', (string) $column) === 1;
            if ($pathCandidate && preg_match('~^[A-Za-z0-9_][A-Za-z0-9_./ -]*\.(pdf|xml|json|csv|docx?|xlsx?|zip)$~i', $trim) === 1 && !str_starts_with($trim, 'http')) {
                $out[$column][$trim] = true;
            }
        }
    }

    return array_map(static fn (array $set): array => array_keys($set), $out);
}

/**
 * Resolve an embedded path against every root it may be relative to: absolute, the project base,
 * the import root (`data/import/`), and the CSV's own directory.
 */
function validate_resolve_embedded(string $path, string $baseDir, string $csvDir): ?string
{
    $base = rtrim($baseDir, '/');
    $candidates = $path[0] === '/' ? [$path] : [$base . '/' . $path, $base . '/data/import/' . $path, rtrim($csvDir, '/') . '/' . $path];
    foreach ($candidates as $c) {
        if (is_file($c)) {
            return realpath($c) ?: $c;
        }
    }

    return null;
}

/**
 * Filter a preflight result against a baseline — a previous preflight or gate JSON report.
 *
 * @param array<string,mixed> $result
 * @return array<string,mixed>
 */
function validate_preflight_apply_baseline(array $result, string $baselinePath, string $baseDir = ''): array
{
    $raw = @file_get_contents($baselinePath);
    $baseline = $raw === false ? null : json_decode($raw, true);
    if (!is_array($baseline)) {
        throw new RuntimeException("preflight: cannot read baseline '{$baselinePath}' (expected a previous preflight JSON report)");
    }
    $groups = array_merge(validate_preflight_groups(), ['priceNetWarnings']);
    foreach ($groups as $group) {
        $known = (array) ($baseline[$group] ?? []);
        if ($known === []) {
            continue;
        }
        $result[$group] = validate_baseline_filter((array) ($result[$group] ?? []), $known, $baseDir);
    }

    return $result;
}

/**
 * The findings that no baseline finding matches. A finding matches a baseline finding with the same
 * signature (validate_finding_signature()), or with the same moved signature
 * (validate_finding_moved_signature()): the shipped finding of a file that a data step renamed,
 * moved to another folder or split per locale.
 *
 * @param list<mixed> $findings
 * @param list<mixed> $baselineFindings
 * @return list<mixed>
 */
function validate_baseline_filter(array $findings, array $baselineFindings, string $baseDir): array
{
    $known = [];
    $moved = [];
    foreach ($baselineFindings as $finding) {
        $known[validate_finding_signature($finding, $baseDir)] = true;
        $signature = validate_finding_moved_signature($finding);
        if ($signature !== null) {
            $moved[$signature] = true;
        }
    }

    return array_values(array_filter($findings, static function (mixed $f) use ($known, $moved, $baseDir): bool {
        if (isset($known[validate_finding_signature($f, $baseDir)])) {
            return false;
        }
        $signature = validate_finding_moved_signature($f);

        return $signature === null || !isset($moved[$signature]);
    }));
}

/**
 * Identity of a finding without its location: the finding minus its volatile count fields, its
 * position fields (`row`, `line`) and its folder and manifest fields (`manifest`, `directory`,
 * `dir`); each file field (`file`, `source`, `path`, `files`) keeps only the file name up to the
 * first dot (`common/DE/glossary.csv` and `common/XX/glossary.de_DE.csv` → `glossary`).
 * Null when the finding names no file: such a finding has no location to lose.
 */
function validate_finding_moved_signature(mixed $finding): ?string
{
    if (!is_array($finding)) {
        return null;
    }
    $stem = static fn (string $path): string => strtolower(explode('.', basename(trim($path)))[0]);
    $named = false;
    foreach (['file', 'source', 'path'] as $key) {
        if (isset($finding[$key]) && is_string($finding[$key])) {
            $finding[$key] = $stem($finding[$key]);
            $named = true;
        }
    }
    if (isset($finding['files'])) {
        $files = is_array($finding['files']) ? $finding['files'] : explode(' + ', (string) $finding['files']);
        $finding['files'] = array_map(static fn (mixed $f): string => $stem((string) $f), $files);
        $named = true;
    }
    if (!$named) {
        return null;
    }
    unset($finding['rows'], $finding['missing'], $finding['blanks'], $finding['row'], $finding['line'], $finding['manifest'], $finding['directory'], $finding['dir']);
    ksort($finding);

    return (string) json_encode($finding);
}

/**
 * One path field of a finding, reduced to the form both sides can agree on: project-relative, no
 * `./` prefix.
 */
function validate_normalise_finding_path(string $value, string $baseDir): string
{
    $value = preg_replace('~^(\./)+~', '', $value) ?? $value;
    if ($value === '') {
        return $value;
    }
    $base = $baseDir === '' ? '' : (realpath($baseDir) ?: rtrim($baseDir, '/'));
    $candidates = $value[0] === '/' ? [$value] : [$value, ($base === '' ? '' : $base . '/' . $value)];
    foreach ($candidates as $candidate) {
        if ($candidate === '' || !file_exists($candidate)) {
            continue;
        }
        $real = realpath($candidate);
        if ($real === false) {
            continue;
        }
        if ($base !== '' && str_starts_with($real, rtrim($base, '/') . '/')) {
            return substr($real, strlen(rtrim($base, '/')) + 1);
        }

        return $real;
    }
    if ($base !== '' && str_starts_with($value, rtrim($base, '/') . '/')) {
        return substr($value, strlen(rtrim($base, '/')) + 1);
    }

    return $value;
}

/**
 * Stable identity of one finding for baseline matching: the finding minus its volatile count
 * fields, its path fields normalised against $baseDir (relative, `./` stripped — otherwise an
 * absolute finding never matches a relative baseline entry and the baseline suppresses nothing),
 * key-sorted, JSON-encoded.
 */
function validate_finding_signature(mixed $finding, string $baseDir = ''): string
{
    if (is_array($finding)) {
        unset($finding['rows'], $finding['missing'], $finding['blanks']);
        foreach (['file', 'path', 'source', 'manifest'] as $key) {
            if (isset($finding[$key]) && is_string($finding[$key])) {
                $finding[$key] = validate_normalise_finding_path($finding[$key], $baseDir);
            }
        }
        ksort($finding);
    }

    return (string) json_encode($finding);
}

/**
 * Build the set of tax_set_name values defined in the manifest's tax source
 * (for the tax-set check: product tax_set_name ⊆ tax.csv — the shipped demo has a singular/plural
 * mismatch, "Standard Tax" used by products vs "Standard Taxes" defined).
 *
 * @param list<array{data_entity:string, source:string, file:string, exists:bool}> $entries
 * @return array<string,bool>
 */
function validate_preflight_tax_set(array $entries): array
{
    $names = [];
    foreach ($entries as $entry) {
        if (!$entry['exists'] || ($entry['data_entity'] !== 'tax' && strtolower(basename($entry['file'])) !== 'tax.csv')) {
            continue;
        }
        $data = validate_read_csv($entry['file']);
        if (!in_array('tax_set_name', $data['header'], true)) {
            continue;
        }
        foreach ($data['rows'] as $row) {
            $v = trim($row['tax_set_name'] ?? '');
            if ($v !== '') {
                $names[$v] = true;
            }
        }
    }

    return $names;
}

/**
 * Per-file generate-mode required-shape checks (C1/C4 + the tax-set check) — shape/entity-specific
 * assertions the generic column checks can't make. These are the ones that pass every
 * refs/unique/required gate then fail (or silently no-op) at import.
 *
 * @param array{data_entity:string, source:string, file:string, exists:bool} $entry
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @param array<string,bool> $taxSetNames
 * @return list<array{check:string, file:string, detail:string}>
 */
function validate_preflight_shape(array $entry, array $data, array $taxSetNames): array
{
    $warnings = [];
    // C1: product-abstract reads color_code unconditionally → absent = 0 rows imported silently.
    if ($entry['data_entity'] === 'product-abstract' && !in_array('color_code', $data['header'], true)) {
        $warnings[] = ['check' => 'color_code', 'file' => $entry['file'], 'detail' => 'product-abstract source has no color_code column — importer reads it unconditionally; every row fails silently'];
    }
    // C4: visibility is an enum (PDP/PLP/Cart/∅), not a boolean.
    if (in_array('visibility', $data['header'], true)) {
        $allowed = ['PDP' => true, 'PLP' => true, 'Cart' => true, '' => true];
        $bad = 0;
        foreach ($data['rows'] as $row) {
            if (!isset($allowed[trim($row['visibility'] ?? '')])) {
                $bad++;
            }
        }
        if ($bad > 0) {
            $warnings[] = ['check' => 'visibility_enum', 'file' => $entry['file'], 'detail' => "{$bad} rows have `visibility` outside {PDP, PLP, Cart, ∅}"];
        }
    }
    // tax-set check: tax_set_name ⊆ the tax source's set.
    if ($taxSetNames !== [] && in_array('tax_set_name', $data['header'], true)) {
        $seen = [];
        foreach ($data['rows'] as $row) {
            $v = trim($row['tax_set_name'] ?? '');
            if ($v !== '' && !isset($taxSetNames[$v]) && !isset($seen[$v])) {
                $seen[$v] = true;
                $warnings[] = ['check' => 'tax_set_name', 'file' => $entry['file'], 'detail' => "tax_set_name '{$v}' is not defined in the tax source"];
            }
        }
    }

    return $warnings;
}

/**
 * Manifest-level required-shape checks (C5/C6) — presence/absence of whole entities.
 *
 * @param array<string,bool> $entityNames
 * @return list<array{check:string, detail:string}>
 */
function validate_preflight_manifest_shape(array $entityNames): array
{
    $warnings = [];
    // C5: product-abstract with no approval-status entity → 0 search docs, invisibly.
    if (isset($entityNames['product-abstract'])) {
        $hasApproval = false;
        foreach ($entityNames as $name => $_) {
            if (str_contains($name, 'approval')) {
                $hasApproval = true;
                break;
            }
        }
        if (!$hasApproval) {
            $warnings[] = ['check' => 'product-approval-status', 'detail' => 'product-abstract is imported but no *approval-status* entity is — unapproved products publish 0 search docs while every other signal reads green'];
        }
    }
    // C6: merchant-product-offer without merchant-product → PDP shows no seller.
    if (isset($entityNames['merchant-product-offer']) && !isset($entityNames['merchant-product'])) {
        $warnings[] = ['check' => 'merchant-product', 'detail' => 'merchant-product-offer is imported but merchant-product (ownership) is not — the PDP shows no seller'];
    }

    return $warnings;
}

/**
 * manifest-diff — enumerate `data_entity` in two import manifests and report which
 * the OLD (reference/demo) manifest imports that the NEW one does not (`missing`),
 * and which the new adds (`added`). For each missing entity it also counts the rows
 * of its source file (if present) so the caller can RANK: rows ≈ the product
 * population → structural/required; rows ≪ population → opt-in demo garnish. Catches
 * behavioural plumbing silently dropped from a hand-assembled manifest with one
 * mechanical diff instead of a manual comparison.
 *
 * @return array{missing: list<array{data_entity:string, source:string, rows:int|null}>, added: list<array{data_entity:string, source:string}>}
 */
function validate_manifest_diff(string $oldYml, string $newYml, string $baseDir): array
{
    $old = validate_manifest_entries($oldYml, $baseDir);
    $new = validate_manifest_entries($newYml, $baseDir);
    $newEntities = [];
    foreach ($new as $entry) {
        if ($entry['data_entity'] !== '') {
            $newEntities[$entry['data_entity']] = true;
        }
    }
    $oldEntities = [];
    foreach ($old as $entry) {
        if ($entry['data_entity'] !== '') {
            $oldEntities[$entry['data_entity']] = true;
        }
    }
    $missing = [];
    $seenMissing = [];
    foreach ($old as $entry) {
        $name = $entry['data_entity'];
        if ($name === '' || isset($newEntities[$name]) || isset($seenMissing[$name])) {
            continue;
        }
        $seenMissing[$name] = true;
        $rows = null;
        if ($entry['exists'] && strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) === 'csv') {
            $rows = count(validate_read_csv($entry['file'])['rows']);
        }
        $missing[] = ['data_entity' => $name, 'source' => $entry['source'], 'rows' => $rows];
    }
    $added = [];
    $seenAdded = [];
    foreach ($new as $entry) {
        $name = $entry['data_entity'];
        if ($name === '' || isset($oldEntities[$name]) || isset($seenAdded[$name])) {
            continue;
        }
        $seenAdded[$name] = true;
        $added[] = ['data_entity' => $name, 'source' => $entry['source']];
    }

    return ['missing' => $missing, 'added' => $added];
}

/**
 * Parse entity-map.yml into rows. Line-based (no YAML lib): a row opens on
 * `- entity:` and collects source/class/why until the next `- entity:`.
 *
 * @return list<array{entity:string, source:string, class:string, why:string, line:int}>
 */
function validate_parse_entity_map(string $path): array
{
    $content = @file_get_contents($path);
    if ($content === false) {
        throw new RuntimeException(sprintf('known-set: cannot read entity map %s', $path));
    }
    $rows = [];
    $cur = null;
    $lineNo = 0;
    foreach (explode("\n", $content) as $line) {
        $lineNo++;
        if (preg_match('/^\s*-\s*entity\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            if ($cur !== null) {
                $rows[] = $cur;
            }
            $cur = ['entity' => trim($m[1], "'\" \t"), 'source' => '', 'class' => '', 'why' => '', 'line' => $lineNo];

            continue;
        }
        if ($cur === null) {
            continue;
        }
        if (preg_match('/^\s*source\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            $cur['source'] = trim($m[1], "'\" \t");
        } elseif (preg_match('/^\s*class\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            $cur['class'] = trim($m[1], "'\" \t");
        } elseif (preg_match('/^\s*why\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            $cur['why'] = trim($m[1], "'\" \t");
        }
    }
    if ($cur !== null) {
        $rows[] = $cur;
    }

    return $rows;
}

/**
 * known-set: keep entity-map.yml honest against the shipped manifest, and keep
 * record counts out of the skills. Grounds every check in the manifest or the
 * map — it does NOT scan prose for identifiers/paths (a `<placeholder>`-templated
 * doc false-positives; `paths` and `product-refs` own that against real files).
 *
 * @return array{
 *   missingFromMap: list<string>,
 *   staleMapRows: list<string>,
 *   badSource: list<array{entity:string, source:string, reason:string}>,
 *   unclassified: list<string>,
 *   structuralNoWhy: list<string>,
 *   counts: list<array{file:string, line:int, match:string}>
 * }
 */
function validate_known_set(string $manifestPath, string $mapPath, string $skillsDir, string $baseDir): array
{
    // Coverage is measured against EVERY data_entity declaration, including the
    // source-less ones (e.g. return-reason) that validate_manifest_entries drops
    // because it can only pair entities that have a source.
    $manifestEntities = [];
    $manifestContent = @file_get_contents($manifestPath);
    if ($manifestContent === false) {
        throw new RuntimeException(sprintf('known-set: cannot read manifest %s', $manifestPath));
    }
    foreach (explode("\n", $manifestContent) as $line) {
        if (preg_match('/^\s*-?\s*data_entity\s*:\s*(.+?)\s*$/', $line, $m) === 1) {
            $manifestEntities[trim($m[1], "'\" \t")] = true;
        }
    }

    $entries = validate_manifest_entries($manifestPath, $baseDir);
    $manBasenames = [];
    $manAnyExists = [];
    foreach ($entries as $e) {
        $ent = $e['data_entity'];
        if ($ent === '') {
            continue;
        }
        $manBasenames[$ent][basename($e['source'])] = true;
        $manAnyExists[$ent] = ($manAnyExists[$ent] ?? false) || $e['exists'];
    }

    $map = validate_parse_entity_map($mapPath);
    $mapEntities = [];
    $unclassified = [];
    $structuralNoWhy = [];
    $badSource = [];
    foreach ($map as $row) {
        $mapEntities[$row['entity']] = true;
        if ($row['class'] === '' || $row['class'] === 'unclassified') {
            $unclassified[] = $row['entity'];
        }
        if ($row['class'] === 'structural' && $row['why'] === '') {
            $structuralNoWhy[] = $row['entity'];
        }
        // A source of `~` means the entity legitimately has no file in this
        // manifest (e.g. return-reason) — nothing to verify.
        if ($row['source'] === '' || $row['source'] === '~' || !isset($manBasenames[$row['entity']])) {
            continue;
        }
        if (!isset($manBasenames[$row['entity']][$row['source']])) {
            $badSource[] = ['entity' => $row['entity'], 'source' => $row['source'], 'reason' => 'not the source the manifest imports for this entity'];
        } elseif (($manAnyExists[$row['entity']] ?? false) === false) {
            $badSource[] = ['entity' => $row['entity'], 'source' => $row['source'], 'reason' => 'source file does not exist on disk'];
        }
    }

    $missingFromMap = array_values(array_diff(array_keys($manifestEntities), array_keys($mapEntities)));
    $staleMapRows = array_values(array_diff(array_keys($mapEntities), array_keys($manifestEntities)));

    return [
        'missingFromMap' => $missingFromMap,
        'staleMapRows' => $staleMapRows,
        'badSource' => $badSource,
        'unclassified' => $unclassified,
        'structuralNoWhy' => $structuralNoWhy,
        'counts' => validate_scan_counts($skillsDir),
    ];
}

/**
 * The record-count gate: scan every `.md` under the skills dir for a bare
 * `N rows|files|entities|...` literal. A zero count (`0 products`) is an
 * emptiness assertion, not a record count — exempt. A line carrying a
 * `count-ok` marker is a deliberate, reviewed exception — exempt.
 *
 * @return list<array{file:string, line:int, match:string}>
 */
function validate_scan_counts(string $skillsDir): array
{
    if (!is_dir($skillsDir)) {
        return [];
    }
    $hits = [];
    // The number allows a comma only BETWEEN digits (thousands separator like
    // 1,178) — never a trailing one, so a JSON list comma (`20, categories`)
    // isn't swallowed into a false hit.
    $re = '/~?\d+(?:,\d{3})* (?:rows|files|entities|products|blocks|labels|SKUs|docs|CSVs|nodes|keys|columns|attributes|categories)\b/';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($skillsDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (strtolower($file->getExtension()) !== 'md') {
            continue;
        }
        $lineNo = 0;
        foreach (explode("\n", (string) file_get_contents($file->getPathname())) as $line) {
            $lineNo++;
            if (str_contains($line, 'count-ok')) {
                continue;
            }
            if (preg_match_all($re, $line, $mm) === 0) {
                continue;
            }
            foreach ($mm[0] as $match) {
                if ((int) ltrim($match, '~') === 0) {
                    continue; // 0 / ~0 is an emptiness assertion, not a record count
                }
                $hits[] = ['file' => $file->getPathname(), 'line' => $lineNo, 'match' => trim($match)];
            }
        }
    }

    return $hits;
}

/**
 * --emit-map: regenerate the map SKELETON from the manifest, preserving the
 * class/why of entities that already exist in the current map and marking new
 * ones `unclassified`. A demo-data bump becomes a diff review, not a retype.
 */
function validate_emit_map(string $manifestPath, string $mapPath, string $baseDir): string
{
    $existing = [];
    if (is_file($mapPath)) {
        foreach (validate_parse_entity_map($mapPath) as $row) {
            $existing[$row['entity']] = $row;
        }
    }
    // entity -> source basename, from the source-paired entries (first occurrence).
    $basename = [];
    foreach (validate_manifest_entries($manifestPath, $baseDir) as $e) {
        if ($e['data_entity'] !== '' && !isset($basename[$e['data_entity']])) {
            $basename[$e['data_entity']] = basename($e['source']);
        }
    }
    // Iterate EVERY data_entity declaration in manifest order — including the
    // source-less ones entries drops — so the skeleton is complete.
    $content = (string) @file_get_contents($manifestPath);
    $seen = [];
    $out = '';
    foreach (explode("\n", $content) as $line) {
        if (preg_match('/^\s*-?\s*data_entity\s*:\s*(.+?)\s*$/', $line, $m) !== 1) {
            continue;
        }
        $ent = trim($m[1], "'\" \t");
        if ($ent === '' || isset($seen[$ent])) {
            continue;
        }
        $seen[$ent] = true;
        $prev = $existing[$ent] ?? null;
        $out .= sprintf("- entity: %s\n", $ent);
        $out .= sprintf("  source: %s\n", ($basename[$ent] ?? '') === '' ? '~' : $basename[$ent]);
        $out .= sprintf("  class: %s\n", $prev['class'] ?? 'unclassified');
        $out .= '  why: ' . json_encode($prev['why'] ?? '', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    return $out;
}

/**
 * @param array{missingFromMap:list<string>, staleMapRows:list<string>, badSource:list<array<string,string>>, unclassified:list<string>, structuralNoWhy:list<string>, counts:list<array<string,mixed>>} $result
 */
function validate_report_known_set(array $result): int
{
    $problems = count($result['missingFromMap'])
        + count($result['staleMapRows'])
        + count($result['badSource'])
        + count($result['unclassified'])
        + count($result['structuralNoWhy'])
        + count($result['counts']);
    $exit = $problems === 0 ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'known-set',
        'problemCount' => $problems,
        'missingFromMap' => $result['missingFromMap'],
        'staleMapRows' => $result['staleMapRows'],
        'badSource' => $result['badSource'],
        'unclassified' => $result['unclassified'],
        'structuralNoWhy' => $result['structuralNoWhy'],
        'counts' => $result['counts'],
        'errors' => [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------

/**
 * Families whose consumer cell is a comma-separated LIST by importer contract —
 * `ProductAbstractWriterStep::getCategoryKeys()` explodes `category_key` on `,`, and a comma list
 * is the only shipped way to put an abstract in a second category.
 *
 * @return array<string,bool>
 */
function validate_manifest_ref_list_families(): array
{
    return ['category_key' => true];
}

/**
 * Built-in referential registry, keyed by the CONSUMER column name (convention,
 * not a per-project schema). Each family lists the producer (data_entity, column)
 * pairs that DEFINE the key; every other occurrence of that column name across the
 * manifest's files is a consumer, checked against the union of its producers. A
 * family whose producer entity is absent from the manifest is left UNCHECKED —
 * never flagged, since without producers every value would be a false orphan.
 *
 * @return array<string, list<array{0: string, 1: string}>>
 */
function validate_manifest_ref_registry(): array
{
    return [
        'abstract_sku' => [['product-abstract', 'abstract_sku']],
        'concrete_sku' => [['product-concrete', 'concrete_sku']],
        'sku' => [['product-abstract', 'abstract_sku'], ['product-concrete', 'concrete_sku']],
        'merchant_reference' => [['merchant', 'merchant_reference']],
        'product_offer_reference' => [['product-offer', 'product_offer_reference'], ['merchant-product-offer', 'product_offer_reference']],
        'category_key' => [['category', 'category_key']],
        'sales_unit_key' => [['product-measurement-sales-unit', 'sales_unit_key']],
    ];
    // NOTE: only families with a DISTINCTIVE column name belong here — a column
    // used by only its producer + consumers. Generic columns (e.g. product-label's
    // `name`, shared by many entities) CANNOT be expressed by this column-name
    // convention without cross-entity false positives; check those with a targeted
    // `refs --ref-file` instead. This registry is a convenience net, not the whole
    // FK graph — see the `spryker-import-tools` doc.
}

/**
 * Sweep the whole FK graph of a manifest by column-name convention: build each
 * key family's producer value set from the entity that defines it, then flag
 * every consumer cell whose value has no producer. Catches orphaned relations a
 * hand-picked `refs` run misses — an offer referencing a missing product or
 * merchant, a `*_store` row referencing a missing parent, and the like.
 *
 * @return array{findings: list<array{family: string, file: string, column: string, row: int, value: string}>, checked: list<string>, unchecked: list<string>}
 */
function validate_manifest_refs(string $ymlPath, string $baseDir): array
{
    $entries = validate_manifest_entries($ymlPath, $baseDir);
    $registry = validate_manifest_ref_registry();

    $entityFiles = [];
    foreach ($entries as $entry) {
        if ($entry['exists'] && strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) === 'csv') {
            $entityFiles[$entry['data_entity']][] = $entry['file'];
        }
    }

    $producers = [];
    $producerCols = [];
    $checked = [];
    $unchecked = [];
    foreach ($registry as $family => $pairs) {
        $values = [];
        $present = false;
        foreach ($pairs as [$entity, $column]) {
            $producerCols[$family][$entity][$column] = true;
            foreach ($entityFiles[$entity] ?? [] as $file) {
                $present = true;
                foreach (validate_read_csv($file)['rows'] as $row) {
                    $value = $row[$column] ?? '';
                    if ($value !== '') {
                        $values[$value] = true;
                    }
                }
            }
        }
        if ($present) {
            $producers[$family] = $values;
            $checked[] = $family;
            continue;
        }
        $unchecked[] = $family;
    }

    $findings = [];
    foreach ($entries as $entry) {
        if (!$entry['exists'] || strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) !== 'csv') {
            continue;
        }
        $data = validate_read_csv($entry['file']);
        foreach ($data['header'] as $column) {
            if (!isset($producers[$column]) || isset($producerCols[$column][$entry['data_entity']][$column])) {
                continue;
            }
            $allowed = $producers[$column];
            $isList = isset(validate_manifest_ref_list_families()[$column]);
            foreach ($data['rows'] as $i => $row) {
                $cell = $row[$column] ?? '';
                if ($cell === '') {
                    continue;
                }
                foreach ($isList ? array_map('trim', explode(',', $cell)) : [$cell] as $value) {
                    if ($value !== '' && !isset($allowed[$value])) {
                        $findings[] = ['family' => $column, 'file' => $entry['file'], 'column' => $column, 'row' => $i + 2, 'value' => $value];
                    }
                }
            }
        }
    }

    return ['findings' => $findings, 'checked' => $checked, 'unchecked' => $unchecked];
}

/**
 * @param array{findings: list<array{family: string, file: string, column: string, row: int, value: string}>, checked: list<string>, unchecked: list<string>} $result
 */
function validate_report_manifest_refs(array $result, int $cap = 200): int
{
    $total = count($result['findings']);
    $exit = $total === 0 ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'manifest-refs',
        'findingCount' => $total,
        'findings' => array_slice($result['findings'], 0, $cap),
        'checked' => $result['checked'],
        'unchecked' => $result['unchecked'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * List CSV files under the given roots that no active manifest source references
 * — dead files that make the import tree lie about what is actually loaded. The
 * complement of `paths` (paths: every source resolves to a file; orphan-files:
 * every file is a source). Roots that are not directories are ignored.
 *
 * @param list<string> $roots
 * @return array{findings: list<array{file: string}>, onDisk: int, referenced: int}
 */
function validate_orphan_files(string $ymlPath, array $roots, string $baseDir): array
{
    $referenced = [];
    foreach (validate_manifest_entries($ymlPath, $baseDir) as $entry) {
        $real = realpath($entry['file']);
        if ($real === false) {
            continue;
        }
        $referenced[$real] = true;
        if (strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) !== 'csv') {
            continue;
        }
        foreach (validate_embedded_paths(validate_read_csv($entry['file'])) as $paths) {
            foreach ($paths as $path) {
                $realRef = validate_resolve_embedded($path, $baseDir, dirname($entry['file']));
                if ($realRef !== null) {
                    $referenced[$realRef] = true;
                }
            }
        }
    }

    $onDisk = [];
    foreach ($roots as $root) {
        if (!is_dir($root)) {
            continue;
        }
        foreach (validate_discover_import_files($root) as $file) {
            $real = realpath($file);
            if ($real !== false) {
                $onDisk[$real] = true;
            }
        }
    }

    $findings = [];
    foreach (array_keys($onDisk) as $file) {
        if (!isset($referenced[$file])) {
            $findings[] = ['file' => $file];
        }
    }

    return ['findings' => $findings, 'onDisk' => count($onDisk), 'referenced' => count($referenced)];
}

/**
 * @param array{findings: list<array{file: string}>, onDisk: int, referenced: int} $result
 */
function validate_report_orphan_files(array $result): int
{
    $total = count($result['findings']);
    $exit = $total === 0 ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'orphan-files',
        'findingCount' => $total,
        'findings' => $result['findings'],
        'onDisk' => $result['onDisk'],
        'referenced' => $result['referenced'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * Every import ASSET under a root — all file types, not only CSV.
 *
 * @return list<string>
 */
function validate_discover_import_files(string $dir): array
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $files = [];
    foreach ($iterator as $entry) {
        if (!$entry->isFile()) {
            continue;
        }
        $name = $entry->getFilename();
        $ext = strtolower($entry->getExtension());
        if ($name[0] === '.' || $ext === 'yml' || $ext === 'yaml' || preg_match('/^readme/i', $name) === 1) {
            continue;
        }
        $files[] = $entry->getPathname();
    }
    sort($files);

    return $files;
}

/**
 * The active catalogue manifests of a clone: `data/import/local/full_*.yml` under $baseDir (the
 * wizard's `full_<REGION>.yml` naming).
 *
 * @return list<string>
 */
function validate_discover_manifests(string $baseDir, string $subdir = 'data/import/local'): array
{
    $base = rtrim($baseDir, '/');
    $found = glob($base . '/' . trim($subdir, '/') . '/full_*.yml') ?: [];
    $regions = validate_deploy_regions($base . '/deploy.dev.yml');
    if ($regions !== []) {
        $found = array_values(array_filter($found, static function (string $f) use ($regions): bool {
            return preg_match('/full_(.+)\.yml$/', basename($f), $m) === 1 && in_array($m[1], $regions, true);
        }));
    }
    foreach (glob($base . '/config/install/docker.yml') ?: [] as $recipe) {
        $content = @file_get_contents($recipe);
        if ($content === false) {
            continue;
        }
        if (preg_match_all('/data:import\s+--config=([^\s\'"]+)/', $content, $m) > 0) {
            foreach ($m[1] as $path) {
                if (str_contains($path, '$')) {
                    continue;
                }
                $full = $path[0] === '/' ? $path : $base . '/' . $path;
                if (is_file($full)) {
                    $found[] = $full;
                }
            }
        }
    }
    $found = array_values(array_unique(array_map(static fn (string $f): string => realpath($f) ?: $f, $found)));
    sort($found);

    return $found;
}

/**
 * Region keys of a deploy file's top-level `regions:` block (targeted line scan, not a YAML parser
 * — the same approach the manifest reader takes).
 *
 * @return list<string>
 */
function validate_deploy_regions(string $deployFile): array
{
    $content = @file_get_contents($deployFile);
    if ($content === false) {
        return [];
    }
    $regions = [];
    $inBlock = false;
    $indent = null;
    foreach (explode("\n", $content) as $line) {
        if (preg_match('/^regions:\s*$/', $line) === 1) {
            $inBlock = true;
            continue;
        }
        if ($inBlock) {
            if (preg_match('/^\S/', $line) === 1) {
                break;
            }
            if (preg_match('/^( +)([A-Za-z0-9_-]+):\s*$/', $line, $m) === 1) {
                $indent ??= strlen($m[1]);
                if (strlen($m[1]) === $indent) {
                    $regions[] = $m[2];
                }
            }
        }
    }

    return $regions;
}

/**
 * Project locales from the manifest's locale-store sources (`locale_name`, else `locale`).
 *
 * @param list<array{data_entity:string, source:string, file:string, exists:bool}> $entries
 * @return list<string>
 */
function validate_discover_locales(array $entries): array
{
    $locales = [];
    foreach ($entries as $entry) {
        $base = strtolower(basename($entry['file']));
        if (!$entry['exists'] || ($entry['data_entity'] !== 'locale-store' && !str_contains($base, 'locale_store'))) {
            continue;
        }
        $data = validate_read_csv($entry['file']);
        $col = in_array('locale_name', $data['header'], true) ? 'locale_name' : (in_array('locale', $data['header'], true) ? 'locale' : null);
        if ($col === null) {
            continue;
        }
        foreach ($data['rows'] as $row) {
            $v = trim($row[$col] ?? '');
            if ($v !== '') {
                $locales[$v] = true;
            }
        }
    }
    $out = array_keys($locales);
    sort($out);

    return $out;
}

/**
 * Declared stores from the manifests' `store` sources (column `name`).
 *
 * @param list<array{data_entity:string, source:string, file:string, exists:bool}> $entries
 * @return list<string>
 */
function validate_discover_stores(array $entries): array
{
    $stores = [];
    foreach ($entries as $entry) {
        if (!$entry['exists'] || ($entry['data_entity'] !== 'store' && strtolower(basename($entry['file'])) !== 'store.csv')) {
            continue;
        }
        $data = validate_read_csv($entry['file']);
        if (!in_array('name', $data['header'], true)) {
            continue;
        }
        foreach ($data['rows'] as $row) {
            $v = trim($row['name'] ?? '');
            if ($v !== '') {
                $stores[$v] = true;
            }
        }
    }
    $out = array_keys($stores);
    sort($out);

    return $out;
}

/**
 * inventory — every manifest source with its entity, row count and a sample of its free-text
 * values.
 *
 * @return list<array{entity:string, source:string, rows:int|null, columns:int|null, sample:list<string>}>
 */
function validate_inventory(string $ymlPath, string $baseDir): array
{
    $out = [];
    foreach (validate_manifest_entries($ymlPath, $baseDir) as $entry) {
        $row = ['entity' => $entry['data_entity'], 'source' => $entry['source'], 'rows' => null, 'columns' => null, 'sample' => []];
        if ($entry['exists'] && strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) === 'csv') {
            try {
                $data = validate_read_csv($entry['file']);
                $row['rows'] = count($data['rows']);
                $row['columns'] = count($data['header']);
                $row['sample'] = validate_inventory_sample($data);
            } catch (Throwable $e) {
                $row['sample'] = ['UNREADABLE: ' . $e->getMessage()];
            }
        } elseif (!$entry['exists']) {
            $row['sample'] = ['MISSING FILE'];
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * Up to four distinctive text cells from the first rows — prose columns first
 * (name/title/description/translation/value/label/text/content), then anything that is neither
 * numeric, a key, nor a URL.
 *
 * @param array{header: list<string>, rows: list<array<string,string>>} $data
 * @return list<string>
 */
function validate_inventory_sample(array $data, int $max = 4): array
{
    $sample = [];
    $prose = [];
    $other = [];
    foreach ($data['header'] as $col) {
        if (preg_match('/(name|title|description|translation|value|label|text|content|heading)/i', $col) === 1 && preg_match('/(_key|sku|code|url|path|iso)/i', $col) !== 1) {
            $prose[] = $col;
        } else {
            $other[] = $col;
        }
    }
    foreach ([$prose, $other] as $cols) {
        foreach (array_slice($data['rows'], 0, 3) as $row) {
            foreach ($cols as $col) {
                $v = trim((string) ($row[$col] ?? ''));
                if ($v === '' || is_numeric($v) || str_starts_with($v, 'http') || mb_strlen($v) < 4 || preg_match('/^[\w.\-]+$/', $v) === 1) {
                    continue;
                }
                $v = preg_replace('/\s+/', ' ', strip_tags($v)) ?? $v;
                $v = mb_substr($v, 0, 60);
                if (!in_array($v, $sample, true)) {
                    $sample[] = $v;
                }
                if (count($sample) >= $max) {
                    return $sample;
                }
            }
        }
    }

    return $sample;
}

/** @param list<array<string,mixed>> $rows */
function validate_report_inventory(array $rows, bool $plain): int
{
    if (validate_quiet()) {
        return 0;
    }
    if ($plain) {
        echo "entity\trows\tsource\tsample\n";
        foreach ($rows as $r) {
            echo $r['entity'] . "\t" . ($r['rows'] ?? '?') . "\t" . $r['source'] . "\t" . implode(' | ', $r['sample']) . "\n";
        }

        return 0;
    }
    echo json_encode(['status' => 'ok', 'check' => 'inventory', 'sourceCount' => count($rows), 'sources' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return 0;
}

/**
 * sku-coverage — the complement of `refs`: not "does this reference resolve" but "is this SKU
 * present in every file its peers are in".
 *
 * @return array{findings: list<array{family:string, sku:string, missingFrom:list<string>, presentIn:int}>, families: array<string, array{skus:int, coreFiles:list<string>}>}
 */
function validate_sku_coverage(string $ymlPath, string $baseDir, float $coreRatio = 0.8): array
{
    $entries = validate_manifest_entries($ymlPath, $baseDir);
    $abstract = [];
    $concrete = [];
    $perFile = [];
    foreach ($entries as $entry) {
        if (!$entry['exists'] || strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) !== 'csv' || validate_is_vendor_source($entry['file'], $baseDir)) {
            continue;
        }
        $data = validate_read_csv($entry['file']);
        foreach ($data['header'] as $col) {
            if (preg_match('/^(abstract_sku|concrete_sku|sku|product_sku|product_abstract_sku|product_concrete_sku)$/', $col) !== 1) {
                continue;
            }
            foreach ($data['rows'] as $row) {
                $v = trim($row[$col] ?? '');
                if ($v === '') {
                    continue;
                }
                $perFile[$entry['file']][$col][$v] = true;
                if ($entry['data_entity'] === 'product-abstract' && $col === 'abstract_sku') {
                    $abstract[$v] = true;
                }
                if ($entry['data_entity'] === 'product-concrete' && $col === 'concrete_sku') {
                    $concrete[$v] = true;
                }
            }
        }
    }
    $families = ['abstract' => $abstract, 'concrete' => $concrete];
    $result = ['findings' => [], 'families' => []];
    foreach ($families as $family => $skus) {
        if ($skus === []) {
            continue;
        }
        $membership = [];
        foreach ($perFile as $file => $cols) {
            foreach ($cols as $col => $values) {
                foreach ($values as $v => $_) {
                    if (isset($skus[$v])) {
                        $membership[$file][$v] = true;
                    }
                }
            }
        }
        $total = count($skus);
        $core = [];
        foreach ($membership as $file => $present) {
            if (count($present) >= $coreRatio * $total && count($present) < $total) {
                $core[] = $file;
            } elseif (count($present) === $total) {
                $core[] = $file;
            }
        }
        sort($core);
        $result['families'][$family] = ['skus' => $total, 'coreFiles' => array_map('basename', $core)];
        foreach (array_keys($skus) as $sku) {
            $missing = [];
            $present = 0;
            foreach ($core as $file) {
                if (isset($membership[$file][$sku])) {
                    $present++;
                } else {
                    $missing[] = basename($file);
                }
            }
            if ($missing !== []) {
                $result['findings'][] = ['family' => $family, 'sku' => (string) $sku, 'missingFrom' => $missing, 'presentIn' => $present];
            }
        }
    }

    return $result;
}

/** @param array{findings: list<array<string,mixed>>, families: array<string,mixed>} $result */
function validate_report_sku_coverage(array $result, int $cap = 200): int
{
    $total = count($result['findings']);
    $exit = $total === 0 ? 0 : 1;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'warning',
        'check' => 'sku-coverage',
        'findingCount' => $total,
        'findings' => array_slice($result['findings'], 0, $cap),
        'families' => $result['families'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * Gate checks whose findings WARN (exit 1) instead of gating (exit 2).
 *
 * @return array<string,bool>
 */
function validate_gate_warning_checks(): array
{
    return ['store-coverage' => true, 'locale-coverage' => true, 'attribute-glossary' => true, 'bundle-stock' => true, 'tree-scope' => true];
}

/** The values `gate --scope` accepts. */
function validate_gate_scopes(): array
{
    return ['define-stores'];
}

/** The store-definition sources define-stores writes (basenames). */
function validate_store_definition_files(): array
{
    return ['store.csv', 'locale_store.csv', 'currency_store.csv', 'country_store.csv', 'default_locale_store.csv', 'store_context.csv'];
}

/**
 * True when `gate --scope define-stores` defers the finding to project-data: data rows that a store,
 * locale or currency change leaves behind and that only project-data removes or adds.
 * Deferred: a preflight finding of group foreignLocaleColumns or foreignLocaleRows; a preflight
 * finding of group undeclaredStore whose file is not in a directory named after a store it names
 * (such a directory is the store directory define-stores deletes); every threshold-glossary finding
 * (the fix is a glossary row). A finding in a store-definition source is never deferred.
 *
 * @param array<string,mixed> $finding
 */
function validate_gate_defers(string $check, array $finding): bool
{
    $file = (string) ($finding['file'] ?? '');
    if (in_array(strtolower(basename($file)), validate_store_definition_files(), true)) {
        return false;
    }
    if ($check === 'threshold-glossary') {
        return true;
    }
    if ($check !== 'preflight') {
        return false;
    }
    $group = (string) ($finding['group'] ?? '');
    if ($group === 'foreignLocaleColumns' || $group === 'foreignLocaleRows') {
        return true;
    }

    return $group === 'undeclaredStore' && array_intersect(array_map('strval', (array) ($finding['values'] ?? [])), explode('/', dirname($file))) === [];
}

/**
 * Moves the findings that validate_gate_defers() names out of each check's `findings` into its
 * `deferredFindings` (capped at $cap), so they do not gate.
 *
 * @param array<string,array<string,mixed>> $checks
 * @return array{to: string, count: int, groups: array<string,int>}
 */
function validate_gate_defer(array &$checks, int $cap): array
{
    $count = 0;
    $groups = [];
    foreach ($checks as $name => &$check) {
        $kept = [];
        $deferred = [];
        foreach ($check['findings'] as $finding) {
            if (is_array($finding) && validate_gate_defers($name, $finding)) {
                $deferred[] = $finding;
                $label = $name === 'preflight' ? 'preflight/' . ($finding['group'] ?? '') : $name;
                $groups[$label] = ($groups[$label] ?? 0) + 1;
            } else {
                $kept[] = $finding;
            }
        }
        if ($deferred !== []) {
            $check['findings'] = $kept;
            $check['deferredCount'] = count($deferred);
            $check['deferredFindings'] = array_slice($deferred, 0, $cap);
            $count += count($deferred);
        }
    }
    unset($check);
    ksort($groups);

    return ['to' => 'project-data', 'count' => $count, 'groups' => $groups];
}

/**
 * gate — one command, one verdict over the active manifests.
 *
 * @param list<string> $manifests
 * @param list<string> $locales empty → discovered from the locale-store sources
 * @param list<string> $roots   empty → `<base>/data/import`
 * @param string|null $scope    `define-stores`: the findings validate_gate_defers() names do not gate (validate_gate_defer())
 * @return array<string,mixed>
 */
function validate_gate(array $manifests, string $baseDir, array $locales, ?string $baselinePath, array $roots, bool $strict, ?string $scope = null): array
{
    if ($manifests === []) {
        $manifests = validate_discover_manifests($baseDir);
    }
    if ($roots === []) {
        $roots = [rtrim($baseDir, '/') . '/data/import'];
    }
    $checks = [
        'paths' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'preflight' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'manifest-refs' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'threshold-glossary' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'orphan-files' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'sku-coverage' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'duplicate-keys' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'cms-block-store' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'store-coverage' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'locale-coverage' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'attribute-glossary' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'bundle-stock' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
        'tree-scope' => ['status' => 'ok', 'findingCount' => 0, 'findings' => []],
    ];
    $errors = [];
    if ($manifests === []) {
        $errors[] = 'gate: no manifest given and none found under data/import/local/full_*.yml';
    }
    $allEntries = [];
    foreach ($manifests as $manifest) {
        try {
            $allEntries = array_merge($allEntries, validate_manifest_entries($manifest, $baseDir));
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
    if ($locales === []) {
        $locales = validate_discover_locales($allEntries);
    }
    $knownStores = validate_discover_stores($allEntries);
    $gateBaseline = null;
    if ($baselinePath !== null) {
        $raw = @file_get_contents($baselinePath);
        $decoded = $raw === false ? null : json_decode($raw, true);
        if (!is_array($decoded)) {
            $errors[] = "gate: cannot read baseline '{$baselinePath}' (expected a saved gate or preflight JSON report) — recapture it with `gate --save {$baselinePath}` on a clone whose data you trust";
        } elseif (($decoded['check'] ?? '') === 'gate') {
            if (($decoded['errors'] ?? []) !== [] || ($decoded['baselineSafe'] ?? true) === false) {
                $errors[] = "gate: baseline '{$baselinePath}' is CORRUPT — it recorded errors instead of findings (" . implode('; ', array_map('strval', (array) ($decoded['errors'] ?? ['baselineSafe=false']))) . "). Recapture with `gate --save {$baselinePath}`; never `>`.";
            } else {
                $gateBaseline = $decoded;
            }
        }
    }
    $cap = 500;
    foreach ($manifests as $manifest) {
        try {
            foreach (validate_paths($manifest, $baseDir) as $f) {
                $checks['paths']['findings'][] = ['manifest' => $manifest] + $f;
            }
            $pf = validate_preflight($manifest, $baseDir, $locales, $knownStores);
            if ($baselinePath !== null && !$gateBaseline) {
                $pf = validate_preflight_apply_baseline($pf, $baselinePath, $baseDir);
            }
            foreach (validate_preflight_groups() as $group) {
                foreach ((array) ($pf[$group] ?? []) as $f) {
                    $checks['preflight']['findings'][] = ['group' => $group] + (is_array($f) ? $f : ['value' => $f]);
                }
            }
            $checks['preflight']['warningCount'] = ($checks['preflight']['warningCount'] ?? 0) + count($pf['priceNetWarnings']);
            foreach (validate_manifest_refs($manifest, $baseDir)['findings'] as $f) {
                $checks['manifest-refs']['findings'][] = $f;
            }
            foreach (validate_sku_coverage($manifest, $baseDir)['findings'] as $f) {
                $checks['sku-coverage']['findings'][] = $f;
            }
            $dup = validate_duplicate_keys($manifest, $baseDir);
            foreach ($dup['findings'] as $f) {
                $checks['duplicate-keys']['findings'][] = $f;
            }
            foreach ($dup['identical'] as $f) {
                $checks['duplicate-keys']['identicalDuplicates'][] = $f;
            }
            foreach ($dup['additive'] as $f) {
                $checks['duplicate-keys']['additiveDuplicates'][] = $f;
            }
            foreach (validate_cms_block_store($manifest, $baseDir, $knownStores)['findings'] as $f) {
                $checks['cms-block-store']['findings'][] = $f;
            }
            foreach (validate_store_coverage($manifest, $baseDir, $knownStores)['findings'] as $f) {
                $checks['store-coverage']['findings'][] = $f;
            }
            foreach (validate_locale_coverage($manifest, $baseDir, $locales)['findings'] as $f) {
                $checks['locale-coverage']['findings'][] = $f;
            }
            foreach (validate_attribute_glossary($manifest, $baseDir, $locales)['findings'] as $f) {
                $checks['attribute-glossary']['findings'][] = $f;
            }
            foreach (validate_bundle_stock($manifest, $baseDir)['findings'] as $f) {
                $checks['bundle-stock']['findings'][] = $f;
            }
            if ($locales !== []) {
                $tg = validate_threshold_glossary($manifest, $baseDir, $locales);
                foreach ($tg['findings'] as $f) {
                    $checks['threshold-glossary']['findings'][] = $f;
                }
                $checks['threshold-glossary']['thresholdRows'] = ($checks['threshold-glossary']['thresholdRows'] ?? 0) + $tg['thresholdRows'];
            } else {
                $checks['threshold-glossary']['skipped'] = 'no project locales given or discoverable (locale-store source)';
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
    try {
        $referencedAll = [];
        $onDiskAll = [];
        foreach ($manifests as $manifest) {
            $of = validate_orphan_files($manifest, $roots, $baseDir);
            $onDiskAll = $of['onDisk'];
            $orphans = [];
            foreach ($of['findings'] as $f) {
                $orphans[$f['file']] = true;
            }
            $referencedAll[] = $orphans;
        }
        $orphanEverywhere = $referencedAll === [] ? [] : array_intersect_key(...$referencedAll);
        foreach (array_keys($orphanEverywhere) as $file) {
            $checks['orphan-files']['findings'][] = ['file' => $file];
        }
        $checks['orphan-files']['onDisk'] = $onDiskAll;
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
    try {
        $ts = validate_tree_scope($manifests, $baseDir);
        foreach ($ts['findings'] as $f) {
            $checks['tree-scope']['findings'][] = $f;
        }
        $checks['tree-scope']['dirs'] = $ts['dirs'];
        $checks['tree-scope']['expected'] = $ts['expected'];
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }

    if ($gateBaseline !== null) {
        foreach ($checks as $name => &$check) {
            $known = (array) ($gateBaseline['checks'][$name]['findings'] ?? []);
            if ($known === []) {
                continue;
            }
            $before = count($check['findings']);
            $check['findings'] = validate_baseline_filter($check['findings'], $known, $baseDir);
            $check['baselined'] = $before - count($check['findings']);
        }
        unset($check);
    }

    $deferred = $scope === 'define-stores' ? validate_gate_defer($checks, $cap) : null;
    $gating = 0;
    $warnings = 0;
    $summary = [];
    foreach ($checks as $name => &$check) {
        $n = count($check['findings']);
        $check['findingCount'] = $n;
        $check['findings'] = array_slice($check['findings'], 0, $cap);
        if ($n === 0) {
            $check['status'] = 'ok';
            $summary[] = "{$name}: ok";
            continue;
        }
        if ($name === 'orphan-files' && !$strict) {
            $check['status'] = 'warning';
            $warnings += $n;
            $summary[] = "{$name}: {$n} unreferenced file(s) — warning (gates with --strict)";
            continue;
        }
        if ($name === 'sku-coverage') {
            $check['status'] = 'warning';
            $warnings += $n;
            $summary[] = "{$name}: {$n} SKU(s) missing from a file their peers are in — warning";
            continue;
        }
        if (isset(validate_gate_warning_checks()[$name])) {
            $check['status'] = 'warning';
            $warnings += $n;
            $summary[] = "{$name}: {$n} finding(s) — warning";
            continue;
        }
        $check['status'] = 'error';
        $gating += $n;
        $summary[] = "{$name}: {$n} finding(s)";
    }
    unset($check);
    if ($errors !== []) {
        $gating += count($errors);
    }
    if ($deferred !== null && $deferred['count'] > 0) {
        $summary[] = "deferred to project-data: {$deferred['count']} finding(s) — "
            . implode(', ', array_map(static fn (string $g, int $n): string => "{$g} {$n}", array_keys($deferred['groups']), $deferred['groups']))
            . ' (data rows of a removed store or locale, threshold glossary rows; they gate without --scope)';
    }

    return [
        'status' => $gating > 0 ? 'error' : ($warnings > 0 || ($deferred['count'] ?? 0) > 0 ? 'warning' : 'ok'),
        'check' => 'gate',
        'scope' => $scope,
        'deferredCount' => $deferred['count'] ?? 0,
        'deferred' => $deferred['groups'] ?? [],
        'baselineSafe' => $errors === [],
        'gatingCount' => $gating,
        'warningCount' => $warnings,
        'manifests' => $manifests,
        'locales' => $locales,
        'stores' => $knownStores,
        'baseline' => $baselinePath,
        'strict' => $strict,
        'roots' => $roots,
        'summary' => $summary,
        'checks' => $checks,
        'errors' => $errors,
    ];
}

/**
 * @param array<string,mixed> $result
 * @param string|null $savePath `--save`: write the report here after the run — the safe way to
 *                              capture a baseline (a shell redirect truncates the target first)
 */
function validate_report_gate(array $result, ?string $savePath = null): int
{
    $exit = $result['status'] === 'error' ? 2 : ($result['status'] === 'warning' ? 1 : 0);
    if ($savePath !== null) {
        if (($result['baselineSafe'] ?? false) !== true) {
            $result['errors'][] = "gate --save refused: this report could not run its checks (see errors) and must not become a baseline";
            $exit = 2;
        } else {
            $dir = dirname($savePath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            if (@file_put_contents($savePath, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
                $result['errors'][] = "gate --save: cannot write {$savePath}";
                $exit = 2;
            } else {
                $result['saved'] = $savePath;
            }
        }
    }
    if (validate_quiet()) {
        return $exit;
    }
    if ($exit !== 0) {
        $result['help'] = 'validate.php --help gate (one check: validate.php --help <check>)';
    }
    if ($savePath !== null && isset($result['saved'])) {
        echo json_encode(['status' => $result['status'], 'check' => 'gate', 'saved' => $result['saved'] ?? null, 'gatingCount' => $result['gatingCount'], 'warningCount' => $result['warningCount'], 'summary' => $result['summary'], 'manifests' => $result['manifests'], 'locales' => $result['locales'], 'stores' => $result['stores']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        return $exit;
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * threshold-glossary — Sales-Order-Threshold builds its message glossary key at
 * runtime from type+store+currency (`sales-order-threshold.<type>.<store_lc>.<cur_lc>.message`)
 * and looks it up unconditionally; the empty `message_glossary_key` column is NOT
 * an exemption. For every threshold row in the manifest, assert the key resolves in
 * every project locale's glossary. A miss boots green and throws
 * MissingTranslationException only at add-to-cart in the offending store/locale.
 *
 * Files are identified among the manifest's CSV sources by `data_entity` — threshold:
 * `sales-order-threshold`; glossary: `glossary` — so the sweep is scoped to what the
 * active boot imports and does NOT touch `merchant-relationship-sales-order-threshold`
 * (its message keys are auto-generated by its own importer — never glossary-seeded).
 * If a row carries an explicit non-empty `message_glossary_key`, that literal key is
 * checked instead of the derived one (an author override); the empty default derives.
 *
 * @param list<string> $locales project locale iso codes (e.g. nb_NO, pl_PL)
 * @return array{findings: list<array{file:string,row:int,store:string,currency:string,type:string,key:string,locale:string}>, thresholdRows:int, thresholdFiles:int, glossaryFiles:int, locales:list<string>}
 */
function validate_threshold_glossary(string $ymlPath, string $baseDir, array $locales): array
{
    $thresholdFiles = [];
    $glossaryFiles = [];
    foreach (validate_manifest_entries($ymlPath, $baseDir) as $entry) {
        if (!$entry['exists'] || strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) !== 'csv') {
            continue;
        }
        if ($entry['data_entity'] === 'sales-order-threshold') {
            $thresholdFiles[$entry['file']] = true;
        } elseif ($entry['data_entity'] === 'glossary') {
            $glossaryFiles[$entry['file']] = true;
        }
    }

    $glossary = [];
    foreach (array_keys($glossaryFiles) as $file) {
        foreach (validate_read_csv($file)['rows'] as $row) {
            $key = $row['key'] ?? '';
            $locale = $row['locale'] ?? '';
            if ($key !== '' && $locale !== '') {
                $glossary[$key][$locale] = true;
            }
        }
    }

    $findings = [];
    $thresholdRows = 0;
    $skippedRows = 0;
    foreach (array_keys($thresholdFiles) as $file) {
        foreach (validate_read_csv($file)['rows'] as $i => $row) {
            $type = $row['threshold_type_key'] ?? '';
            $store = $row['store'] ?? '';
            $currency = $row['currency'] ?? '';
            // Skip rows the importer itself skips: a blank threshold value writes no
            // record (SalesOrderThresholdWriterStep), and a row missing store/currency/type
            // has no derivable key — counting either would be a false "missing key".
            // Spryker's importer guards on `if ($typeKey && $threshold)`, and '0' is
            // falsy in PHP — so a threshold of 0 (or blank) writes no record and needs
            // no glossary key. Skip both, or the tool demands a key for a row Spryker ignores.
            $thresholdVal = trim($row['threshold'] ?? '');
            if ($type === '' || $store === '' || $currency === '' || $thresholdVal === '' || (float) $thresholdVal === 0.0) {
                $skippedRows++;
                continue;
            }
            $thresholdRows++;
            $explicit = $row['message_glossary_key'] ?? '';
            // The core generator lowercases the WHOLE derived key; a mixed-case authored
            // type would otherwise produce a key that never matches. An explicit
            // message_glossary_key is used verbatim (the author's literal key).
            $key = $explicit !== ''
                ? $explicit
                : strtolower(sprintf('sales-order-threshold.%s.%s.%s.message', $type, $store, $currency));
            foreach ($locales as $locale) {
                if (!isset($glossary[$key][$locale])) {
                    $findings[] = ['file' => $file, 'row' => $i + 2, 'store' => $store, 'currency' => $currency, 'type' => $type, 'key' => $key, 'locale' => $locale];
                }
            }
        }
    }

    $warnings = [];
    if ($thresholdFiles !== [] && $thresholdRows === 0) {
        $warnings[] = 'threshold file(s) found but 0 checkable rows — verify the manifest/CSV parsed as expected before trusting a 0-finding result';
    }

    return [
        'findings' => $findings,
        'thresholdRows' => $thresholdRows,
        'skippedRows' => $skippedRows,
        'thresholdFiles' => count($thresholdFiles),
        'glossaryFiles' => count($glossaryFiles),
        'locales' => array_values($locales),
        'warnings' => $warnings,
    ];
}

/**
 * @param array{findings: list<array{file:string,row:int,store:string,currency:string,type:string,key:string,locale:string}>, thresholdRows:int, skippedRows:int, thresholdFiles:int, glossaryFiles:int, locales:list<string>, warnings:list<string>} $result
 */
function validate_report_threshold_glossary(array $result, int $cap = 200): int
{
    $total = count($result['findings']);
    $exit = $total === 0 ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'threshold-glossary',
        'findingCount' => $total,
        'findings' => array_slice($result['findings'], 0, $cap),
        'thresholdRows' => $result['thresholdRows'],
        'skippedRows' => $result['skippedRows'],
        'thresholdFiles' => $result['thresholdFiles'],
        'glossaryFiles' => $result['glossaryFiles'],
        'locales' => $result['locales'],
        'warnings' => $result['warnings'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * The manifest's own CSV sources, read once, with the entity that imports them and the GROUP they
 * belong to.
 *
 * @return list<array{entity:string, group:string, file:string, data:array{header:list<string>, rows:list<array<string,string>>}}>
 */
function validate_project_sources(string $ymlPath, string $baseDir): array
{
    $out = [];
    foreach (validate_manifest_entries($ymlPath, $baseDir) as $entry) {
        if (!$entry['exists'] || strtolower(pathinfo($entry['file'], PATHINFO_EXTENSION)) !== 'csv') {
            continue;
        }
        if (validate_is_vendor_source($entry['file'], $baseDir)) {
            continue;
        }
        $out[] = [
            'entity' => $entry['data_entity'],
            'group' => $entry['data_entity'] !== '' ? $entry['data_entity'] : strtolower(basename($entry['file'])),
            'file' => $entry['file'],
            'data' => validate_read_csv($entry['file']),
        ];
    }

    return $out;
}

/**
 * Shared engine for store-coverage and locale-coverage: per entity group, count the rows each
 * known value owns across the group's columns, and report a value that has ZERO rows where another
 * value has some.
 *
 * @param list<array{entity:string, group:string, file:string, data:array{header:list<string>, rows:list<array<string,string>>}}> $sources
 * @param array<string,bool> $columns column name → is it a comma-separated list
 * @param list<string> $known
 * @return list<array{group:string, value:string, files:list<string>, present:array<string,int>}>
 */
function validate_value_coverage(array $sources, array $columns, array $known): array
{
    if ($known === []) {
        return [];
    }
    $groups = [];
    foreach ($sources as $source) {
        $cols = array_values(array_filter(array_keys($columns), static fn (string $c): bool => in_array($c, $source['data']['header'], true)));
        if ($cols === []) {
            continue;
        }
        $groups[$source['group']]['files'][] = $source['file'];
        $groups[$source['group']]['counts'] ??= array_fill_keys($known, 0);
        foreach ($source['data']['rows'] as $row) {
            foreach ($cols as $col) {
                $cell = trim($row[$col] ?? '');
                if ($cell === '') {
                    continue;
                }
                foreach ($columns[$col] ? array_map('trim', explode(',', $cell)) : [$cell] as $value) {
                    if ($value !== '' && isset($groups[$source['group']]['counts'][$value])) {
                        $groups[$source['group']]['counts'][$value]++;
                    }
                }
            }
        }
    }
    $findings = [];
    foreach ($groups as $group => $info) {
        $counts = $info['counts'];
        if (array_sum($counts) === 0) {
            continue;
        }
        foreach ($counts as $value => $n) {
            if ($n === 0) {
                $findings[] = [
                    'group' => (string) $group,
                    'value' => (string) $value,
                    'files' => array_map('basename', $info['files']),
                    'present' => array_filter($counts, static fn (int $c): bool => $c > 0),
                ];
            }
        }
    }

    return $findings;
}

/**
 * store-coverage — a declared store with zero rows in an entity other stores have rows in.
 *
 * @param list<string> $stores empty → nothing to check (no store definition in reach)
 * @return array{findings: list<array{group:string, value:string, files:list<string>, present:array<string,int>}>, stores:list<string>, sources:int}
 */
function validate_store_coverage(string $ymlPath, string $baseDir, array $stores): array
{
    $sources = validate_project_sources($ymlPath, $baseDir);
    $columns = ['store' => false, 'store_name' => false, 'included_store_names' => true];

    return [
        'findings' => validate_value_coverage($sources, $columns, $stores),
        'stores' => array_values($stores),
        'sources' => count($sources),
    ];
}

/**
 * locale-coverage — the same asymmetry for locales.
 *
 * @param list<string> $locales
 * @return array{findings: list<array{group:string, value:string, files:list<string>, present:array<string,int>}>, locales:list<string>, sources:int}
 */
function validate_locale_coverage(string $ymlPath, string $baseDir, array $locales): array
{
    $sources = validate_project_sources($ymlPath, $baseDir);
    $columns = ['locale' => false, 'locale_name' => false];

    return [
        'findings' => validate_value_coverage($sources, $columns, $locales),
        'locales' => array_values($locales),
        'sources' => count($sources),
    ];
}

/**
 * Column bases whose two locale cells are IDENTICAL BY DESIGN — a URL slug, an image path, a
 * SKU, an attribute KEY (`attribute_key_1.de_DE` is a key, not prose).
 */
function validate_translation_skip_base(string $base): bool
{
    if (preg_match('/(^|[._-])link[_-]?(?:text|title|label)$/i', $base) === 1) {
        return false; // a link label is display text
    }
    if (preg_match('/(^|\.)is_[a-z_]+$/i', $base) === 1) {
        return true; // a boolean flag such as is_searchable.<locale>
    }
    $skip = [
        'url', 'urls', 'image', 'images', 'imageurl', 'image_url', 'click_url', 'link', 'links', 'sku', 'skus',
        'key', 'keys', 'code', 'codes', 'reference', 'references', 'price', 'prices',
        'css', 'class', 'path', 'template', 'slug', 'id', 'uuid', 'type',
    ];
    foreach (preg_split('/[._-]+/', strtolower($base)) ?: [] as $token) {
        if (in_array($token, $skip, true) || in_array(rtrim($token, '0123456789'), $skip, true)) {
            return true;
        }
    }

    return false;
}

/**
 * The part of a cell a translator would actually change: Twig expressions and HTML tags removed.
 */
function validate_translatable_text(string $cell): string
{
    $stripped = preg_replace('~<(style|script)\b[^>]*>.*?</\1>~su', ' ', $cell) ?? $cell;
    $stripped = preg_replace('/\{[{%].*?[%}]\}/su', ' ', $stripped) ?? $stripped;

    return trim(strip_tags($stripped));
}

/**
 * translation-coverage — for every `<base>.<from>` column that has a `<base>.<to>` twin, the
 * rows whose two cells are non-empty, identical and carry at least three letters.
 *
 * @param list<string> $files
 * @return array{findings: list<array{file:string, base:string, identical:int, compared:int, sample:list<string>}>, filesChecked:int, columnsCompared:int}
 */
function validate_translation_coverage(array $files, string $from, string $to): array
{
    $findings = [];
    $columnsCompared = 0;
    foreach ($files as $file) {
        $data = validate_read_csv($file);
        foreach ($data['header'] as $column) {
            if (!str_ends_with($column, '.' . $from)) {
                continue;
            }
            $base = substr($column, 0, -strlen('.' . $from));
            $twin = $base . '.' . $to;
            if ($base === '' || !in_array($twin, $data['header'], true) || validate_translation_skip_base($base)) {
                continue;
            }
            $columnsCompared++;
            $identical = 0;
            $compared = 0;
            $sample = [];
            foreach ($data['rows'] as $row) {
                $a = trim($row[$column] ?? '');
                $b = trim($row[$twin] ?? '');
                if ($a === '' || $b === '') {
                    continue;
                }
                $compared++;
                $text = validate_translatable_text($a);
                if ($a !== $b || preg_match_all('/\p{L}/u', $text) < 3) {
                    continue;
                }
                $identical++;
                if (count($sample) < 3) {
                    $sample[] = mb_substr(preg_replace('/\s+/', ' ', $text) ?? $text, 0, 60);
                }
            }
            if ($identical > 0) {
                $findings[] = ['file' => $file, 'base' => $base, 'identical' => $identical, 'compared' => $compared, 'sample' => $sample];
            }
        }
    }

    return ['findings' => $findings, 'filesChecked' => count($files), 'columnsCompared' => $columnsCompared];
}

/**
 * Primary key per file, keyed by basename (the dotted variants of one file — `glossary.csv`,
 * `glossary.de_DE.csv` — share the stem, so the lookup uses the stem).
 *
 * @return array<string, list<string>>
 */
function validate_duplicate_key_table(): array
{
    return [
        'company' => ['key'],
        'company_role' => ['company_role_key'],
        'company_business_unit' => ['business_unit_key'],
        'company_user' => ['company_user_key'],
        'product_abstract' => ['abstract_sku'],
        'product_concrete' => ['concrete_sku'],
        'product_stock' => ['concrete_sku', 'name'],
        'cms_block' => ['block_key'],
        'cms_slot' => ['slot_key'],
        'cms_page' => ['page_key'],
        'category' => ['category_key'],
        'glossary' => ['key', 'locale'],
        'customer' => ['customer_reference'],
        'merchant' => ['merchant_reference'],
        'store' => ['name'],
    ];
}

/**
 * The key columns of one file: the table, else `<stem>_key` when the file HAS that column
 * (`product_list.csv` → `product_list_key`).
 *
 * @param list<string> $header
 * @return list<string> empty → this file has no derivable primary key; skip it
 */
function validate_duplicate_key_columns(string $file, array $header): array
{
    $stem = strtolower(explode('.', basename($file))[0]);
    $columns = validate_duplicate_key_table()[$stem] ?? [$stem . '_key'];
    foreach ($columns as $column) {
        if (!in_array($column, $header, true)) {
            return [];
        }
    }

    return $columns;
}

/**
 * duplicate-keys — the same primary key twice in one file.
 *
 * @return array{findings: list<array{file:string, key:string, value:string, rows:int, differing:list<string>}>, additive: list<array{file:string, key:string, duplicates:int, sample:list<string>}>, identical: list<array{file:string, key:string, duplicates:int, sample:list<string>}>, filesChecked:int}
 */
function validate_duplicate_keys(string $ymlPath, string $baseDir): array
{
    $findings = [];
    $additive = [];
    $identical = [];
    $checked = 0;
    foreach (validate_project_sources($ymlPath, $baseDir) as $source) {
        $columns = validate_duplicate_key_columns($source['file'], $source['data']['header']);
        if ($columns === []) {
            continue;
        }
        $checked++;
        $seen = [];
        foreach ($source['data']['rows'] as $row) {
            $key = implode('|', array_map(static fn (string $c): string => trim($row[$c] ?? ''), $columns));
            if (trim($key, '|') === '') {
                continue;
            }
            $seen[$key][] = $row;
        }
        $identicalKeys = [];
        $additiveKeys = [];
        foreach ($seen as $value => $rows) {
            if (count($rows) < 2) {
                continue;
            }
            $differing = [];
            $contradicting = [];
            foreach ($source['data']['header'] as $column) {
                $values = array_unique(array_map(static fn (array $r): string => (string) ($r[$column] ?? ''), $rows));
                if (count($values) < 2) {
                    continue;
                }
                $differing[] = $column;
                if (count(array_filter($values, static fn (string $v): bool => trim($v) !== '')) > 1) {
                    $contradicting[] = $column;
                }
            }
            if ($differing === []) {
                $identicalKeys[] = (string) $value;
                continue;
            }
            if ($contradicting === []) {
                $additiveKeys[] = (string) $value;
                continue;
            }
            $findings[] = [
                'file' => $source['file'],
                'key' => implode('+', $columns),
                'value' => (string) $value,
                'rows' => count($rows),
                'differing' => $contradicting,
            ];
        }
        if ($additiveKeys !== []) {
            $additive[] = ['file' => $source['file'], 'key' => implode('+', $columns), 'duplicates' => count($additiveKeys), 'sample' => array_slice($additiveKeys, 0, 3)];
        }
        if ($identicalKeys !== []) {
            $identical[] = ['file' => $source['file'], 'key' => implode('+', $columns), 'duplicates' => count($identicalKeys), 'sample' => array_slice($identicalKeys, 0, 3)];
        }
    }

    return ['findings' => $findings, 'additive' => $additive, 'identical' => $identical, 'filesChecked' => $checked];
}

/** Is $twin the per-store sibling of $key — `blck-9` and `blck-9-de`? */
function validate_cms_block_twin(string $key, string $twin): bool
{
    foreach ([[$key, $twin], [$twin, $key]] as [$short, $long]) {
        if ($short !== $long && str_starts_with($long, $short) && in_array($long[strlen($short)] ?? '', ['-', '_'], true)) {
            return true;
        }
    }

    return false;
}

/**
 * cms-block-store — an active `block_key` with no `cms_block_store` row is imported, is valid,
 * and renders nothing: block visibility is per store and the default is nowhere.
 *
 * @param list<string> $stores
 * @return array{findings: list<array{kind:string, block:string, store:string, file:string}>, twins: list<array{block:string, store:string, coveredBy:string}>, blocks:int, activeBlocks:int}
 */
function validate_cms_block_store(string $ymlPath, string $baseDir, array $stores): array
{
    $blocks = [];
    $assigned = [];
    $slotRefs = [];
    $blockFile = '';
    $storeFile = '';
    foreach (validate_project_sources($ymlPath, $baseDir) as $source) {
        $stem = strtolower(explode('.', basename($source['file']))[0]);
        $header = $source['data']['header'];
        if (($source['entity'] === 'cms-block' || $stem === 'cms_block') && in_array('block_key', $header, true)) {
            $blockFile = $source['file'];
            foreach ($source['data']['rows'] as $row) {
                $key = trim($row['block_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $active = strtolower(trim($row['active'] ?? '1'));
                $blocks[$key] = ($blocks[$key] ?? false) || !in_array($active, ['', '0', 'false', 'no'], true);
            }
        } elseif (($source['entity'] === 'cms-block-store' || $stem === 'cms_block_store') && in_array('block_key', $header, true)) {
            $storeFile = $source['file'];
            $col = in_array('store_name', $header, true) ? 'store_name' : 'store';
            foreach ($source['data']['rows'] as $row) {
                $key = trim($row['block_key'] ?? '');
                $store = trim($row[$col] ?? '');
                if ($key !== '' && $store !== '') {
                    $assigned[$key][$store] = true;
                }
            }
        } elseif (($source['entity'] === 'cms-slot-block' || $stem === 'cms_slot_block') && in_array('block_key', $header, true)) {
            foreach ($source['data']['rows'] as $row) {
                $key = trim($row['block_key'] ?? '');
                if ($key !== '') {
                    $slotRefs[$key] = $source['file'];
                }
            }
        }
    }
    $findings = [];
    $twins = [];
    if ($blocks === []) {
        return ['findings' => [], 'twins' => [], 'blocks' => 0, 'activeBlocks' => 0];
    }
    $active = 0;
    foreach ($blocks as $key => $isActive) {
        if (!$isActive) {
            continue;
        }
        $active++;
        if (!isset($assigned[$key])) {
            $findings[] = ['kind' => 'noStoreRow', 'block' => (string) $key, 'store' => '', 'file' => $storeFile !== '' ? $storeFile : $blockFile];
            continue;
        }
        foreach ($stores as $store) {
            if (isset($assigned[$key][$store])) {
                continue;
            }
            $coveredBy = '';
            foreach (array_keys($assigned) as $other) {
                if (isset($assigned[$other][$store]) && validate_cms_block_twin((string) $key, (string) $other)) {
                    $coveredBy = (string) $other;
                    break;
                }
            }
            if ($coveredBy !== '') {
                $twins[] = ['block' => (string) $key, 'store' => $store, 'coveredBy' => $coveredBy];
                continue;
            }
            $findings[] = ['kind' => 'storeMissing', 'block' => (string) $key, 'store' => $store, 'file' => $storeFile];
        }
    }
    foreach ($slotRefs as $key => $file) {
        if (!isset($blocks[$key])) {
            $findings[] = ['kind' => 'unknownBlock', 'block' => (string) $key, 'store' => '', 'file' => $file];
        }
    }

    return ['findings' => $findings, 'twins' => $twins, 'blocks' => count($blocks), 'activeBlocks' => $active];
}

/**
 * attribute-glossary — every project attribute key needs a `product.attribute.<key>` glossary
 * row in every locale, or the PDP prints the raw key.
 *
 * @param list<string> $locales
 * @return array{findings: list<array{key:string, locale:string, glossaryKey:string}>, attributeKeys:int, glossaryRows:int}
 */
function validate_attribute_glossary(string $ymlPath, string $baseDir, array $locales): array
{
    $keys = [];
    $glossary = [];
    $glossaryRows = 0;
    foreach (validate_project_sources($ymlPath, $baseDir) as $source) {
        $stem = strtolower(explode('.', basename($source['file']))[0]);
        $header = $source['data']['header'];
        if ($source['entity'] === 'glossary' || $stem === 'glossary') {
            foreach ($source['data']['rows'] as $row) {
                $glossaryRows++;
                $key = trim($row['key'] ?? '');
                $locale = trim($row['locale'] ?? '');
                if ($key !== '') {
                    $glossary[$key][$locale] = true;
                }
            }
            continue;
        }
        $column = null;
        if ($source['entity'] === 'product-attribute-key' || $stem === 'product_attribute_key') {
            $column = in_array('attribute_key', $header, true) ? 'attribute_key' : 'key';
        } elseif ($source['entity'] === 'product-management-attribute' || $stem === 'product_management_attribute') {
            $column = in_array('key', $header, true) ? 'key' : 'attribute_key';
        }
        if ($column === null || !in_array($column, $header, true)) {
            continue;
        }
        foreach ($source['data']['rows'] as $row) {
            $key = trim($row[$column] ?? '');
            if ($key !== '') {
                $keys[$key] = true;
            }
        }
    }
    $findings = [];
    if ($glossary === [] || $locales === []) {
        return ['findings' => [], 'attributeKeys' => count($keys), 'glossaryRows' => $glossaryRows];
    }
    foreach (array_keys($keys) as $key) {
        $glossaryKey = 'product.attribute.' . $key;
        foreach ($locales as $locale) {
            if (!isset($glossary[$glossaryKey][$locale])) {
                $findings[] = ['key' => (string) $key, 'locale' => $locale, 'glossaryKey' => $glossaryKey];
            }
        }
    }

    return ['findings' => $findings, 'attributeKeys' => count($keys), 'glossaryRows' => $glossaryRows];
}

/**
 * bundle-stock — a configurable bundle slot offers the concretes of its product list; one with
 * zero stock is offered and cannot be added.
 *
 * @return array{findings: list<array{list:string, sku:string, reason:string}>, slots:int, concretes:int}
 */
function validate_bundle_stock(string $ymlPath, string $baseDir): array
{
    $slotLists = [];
    $listToConcrete = [];
    $stock = [];
    $stockFiles = 0;
    foreach (validate_project_sources($ymlPath, $baseDir) as $source) {
        $stem = strtolower(explode('.', basename($source['file']))[0]);
        $header = $source['data']['header'];
        if (($source['entity'] === 'configurable-bundle-template-slot' || $stem === 'configurable_bundle_template_slot') && in_array('product_list_key', $header, true)) {
            foreach ($source['data']['rows'] as $row) {
                $key = trim($row['product_list_key'] ?? '');
                if ($key !== '') {
                    $slotLists[$key] = true;
                }
            }
        } elseif ($stem === 'product_list_to_concrete_product' || $source['entity'] === 'product-list-product-concrete' || $source['entity'] === 'product-list-to-concrete-product') {
            foreach ($source['data']['rows'] as $row) {
                $key = trim($row['product_list_key'] ?? '');
                $sku = trim($row['concrete_sku'] ?? '');
                if ($key !== '' && $sku !== '') {
                    $listToConcrete[$key][$sku] = true;
                }
            }
        } elseif (($source['entity'] === 'product-stock' || $stem === 'product_stock') && in_array('concrete_sku', $header, true)) {
            $stockFiles++;
            foreach ($source['data']['rows'] as $row) {
                $sku = trim($row['concrete_sku'] ?? '');
                if ($sku === '') {
                    continue;
                }
                $never = strtolower(trim($row['is_never_out_of_stock'] ?? ''));
                $ok = (float) trim($row['quantity'] ?? '0') > 0 || in_array($never, ['1', 'true', 'yes'], true);
                $stock[$sku] = ($stock[$sku] ?? false) || $ok;
            }
        }
    }
    if ($slotLists === [] || $stockFiles === 0) {
        return ['findings' => [], 'slots' => count($slotLists), 'concretes' => 0];
    }
    $findings = [];
    $concretes = 0;
    foreach (array_keys($slotLists) as $list) {
        foreach (array_keys($listToConcrete[$list] ?? []) as $sku) {
            $concretes++;
            if (!isset($stock[$sku])) {
                $findings[] = ['list' => (string) $list, 'sku' => (string) $sku, 'reason' => 'no product_stock row'];
            } elseif (!$stock[$sku]) {
                $findings[] = ['list' => (string) $list, 'sku' => (string) $sku, 'reason' => 'quantity 0 and not is_never_out_of_stock'];
            }
        }
    }

    return ['findings' => $findings, 'slots' => count($slotLists), 'concretes' => $concretes];
}

/**
 * tree-scope — every project `source:` must live under ONE top-level directory below
 * `data/import/`.
 *
 * @param list<string> $manifests
 * @return array{findings: list<array{manifest:string, source:string, dir:string}>, dirs: array<string,int>, expected:string}
 */
function validate_tree_scope(array $manifests, string $baseDir): array
{
    $seen = [];
    $where = [];
    foreach ($manifests as $manifest) {
        foreach (validate_manifest_entries($manifest, $baseDir) as $entry) {
            if (validate_is_vendor_source($entry['file'], $baseDir)) {
                continue;
            }
            $rel = ltrim(validate_relative_path($entry['file'], $baseDir), '/');
            if (!str_starts_with($rel, 'data/import/')) {
                $dir = 'OUTSIDE data/import/';
            } else {
                $rest = substr($rel, strlen('data/import/'));
                $dir = str_contains($rest, '/') ? explode('/', $rest)[0] : '(data/import root)';
            }
            $seen[$dir] = ($seen[$dir] ?? 0) + 1;
            $where[$dir][] = ['manifest' => basename($manifest), 'source' => $entry['source'], 'dir' => $dir];
        }
    }
    if (count($seen) < 2) {
        return ['findings' => [], 'dirs' => $seen, 'expected' => (string) (array_key_first($seen) ?? '')];
    }
    arsort($seen);
    $expected = (string) array_key_first($seen);
    $findings = [];
    foreach ($where as $dir => $rows) {
        if ($dir === $expected) {
            continue;
        }
        foreach ($rows as $row) {
            $findings[] = $row;
        }
    }

    return ['findings' => $findings, 'dirs' => $seen, 'expected' => $expected];
}

/**
 * Split a needs-list value into items: commas separate items only OUTSIDE brackets and never
 * between two digits (`109,99`), a trailing ` # comment` and one outer `[ ]` are dropped, and
 * parenthesised text inside an item is removed (`jacket (kit 109,99 €)` → `jacket`).
 *
 * @return list<string>
 */
function validate_needs_split(string $value): array
{
    $value = trim((string) preg_replace('~\s+#.*$~u', '', $value));
    if (preg_match('~^\[(.*)\]$~su', $value, $m) === 1) {
        $value = trim($m[1]);
    }
    $items = [];
    $buf = '';
    $depth = 0;
    $chars = preg_split('~~u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($chars as $i => $ch) {
        if ($ch === '(' || $ch === '[' || $ch === '{') {
            $depth++;
        } elseif (($ch === ')' || $ch === ']' || $ch === '}') && $depth > 0) {
            $depth--;
        }
        $betweenDigits = ctype_digit($chars[$i - 1] ?? '') && ctype_digit($chars[$i + 1] ?? '');
        if ($ch === ',' && $depth === 0 && !$betweenDigits) {
            $items[] = $buf;
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $items[] = $buf;
    $out = [];
    foreach ($items as $item) {
        do {
            $item = (string) preg_replace('~\([^()]*\)|\[[^\[\]]*\]~u', '', $item, -1, $n);
        } while ($n > 0);
        $item = trim($item, " \t`'\"");
        if ($item !== '') {
            $out[] = $item;
        }
    }

    return $out;
}

/**
 * A needs-list product/category/facet/block value is checked only when it reads as an
 * identifier (a SKU or key: no whitespace, no currency or prose punctuation). A prose value is
 * reported as `skipped`, never as a finding.
 */
function validate_needs_is_identifier(string $item): bool
{
    return preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/+\-]*$~', $item) === 1;
}

/**
 * Parse a demo needs list: `## <ID>` sections with `products:` / `categories:` / `facets:` /
 * `blocks:` / `persona:` / `wording:` lines (synonyms accepted). Each beat also carries
 * `skipped` — values that are not identifiers, so the check cannot look them up.
 *
 * @return array<string, array<string, mixed>>
 */
function validate_parse_needs(string $path): array
{
    $out = [];
    if (!is_file($path)) {
        return $out;
    }
    $id = null;
    $keys = ['persona', 'personas', 'actor', 'actors', 'products', 'skus', 'categories', 'facets', 'attributes', 'blocks', 'wording', 'strings'];
    foreach (explode("\n", (string) file_get_contents($path)) as $line) {
        if (preg_match('~^##+\s+([A-Za-z0-9][A-Za-z0-9._-]*)\s*(?:[—:-]\s*(.*))?$~u', trim($line), $m) === 1) {
            $id = $m[1];
            $out[$id] = ['title' => trim($m[2] ?? ''), 'persona' => [], 'products' => [], 'categories' => [], 'facets' => [], 'blocks' => [], 'wording' => [], 'skipped' => []];
            continue;
        }
        if ($id === null || preg_match('~^\s*[-*]?\s*([A-Za-z_]+)\s*:\s*(.+)$~', $line, $m) !== 1) {
            continue;
        }
        $key = strtolower($m[1]);
        if (!in_array($key, $keys, true)) {
            continue;
        }
        $value = trim($m[2]);
        if ($key === 'wording' || $key === 'strings') {
            if (preg_match_all('~["“]([^"”]+)["”]~u', $value, $q) > 0) {
                $out[$id]['wording'] = array_merge($out[$id]['wording'], $q[1]);
            } elseif ($value !== '') {
                $out[$id]['wording'][] = $value;
            }
            continue;
        }
        $target = match ($key) {
            'personas', 'actor', 'actors' => 'persona',
            'skus' => 'products',
            'attributes' => 'facets',
            default => $key,
        };
        if ($target === 'persona') {
            // Only an address is checked; take every address on the line, prose around it or not.
            if (preg_match_all('~[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}~', $value, $em) > 0) {
                $out[$id]['persona'] = array_merge($out[$id]['persona'], $em[0]);
            } else {
                $out[$id]['persona'] = array_merge($out[$id]['persona'], validate_needs_split($value));
            }
            continue;
        }
        foreach (validate_needs_split($value) as $item) {
            if (validate_needs_is_identifier($item)) {
                $out[$id][$target][] = $item;
            } else {
                $out[$id]['skipped'][] = ['key' => $target, 'value' => $item, 'reason' => 'not an identifier — rewrite the line to SKUs / keys so the check can look it up'];
            }
        }
    }

    return $out;
}

/** Does the data support the demo? */
function validate_demo_needs(string $needsPath, array $manifests, string $baseDir): array
{
    $beats = validate_parse_needs($needsPath);
    if ($beats === []) {
        return ['findings' => [], 'beats' => [], 'errors' => ["no needs found in {$needsPath} — expected `## <ID>` sections with `products:` / `categories:` / `wording:` lines"]];
    }
    $abstract = [];
    $concreteOf = [];
    $concreteSeen = [];
    $stock = [];
    $categories = [];
    $attributeKeys = [];
    $blocks = [];
    $customers = [];
    $text = [];
    foreach ($manifests as $manifest) {
        foreach (validate_project_sources($manifest, $baseDir) as $source) {
            $stem = strtolower(explode('.', basename($source['file']))[0]);
            $header = $source['data']['header'];
            $rows = $source['data']['rows'];
            if ($stem === 'product_abstract') {
                foreach ($rows as $row) {
                    $sku = trim($row['abstract_sku'] ?? '');
                    if ($sku === '') {
                        continue;
                    }
                    $attrs = $abstract[$sku] ?? [];
                    foreach ($header as $col) {
                        if (preg_match('~^attribute_key_(\d+)$~', $col, $m) === 1) {
                            $k = trim($row[$col] ?? '');
                            $v = trim($row['value_' . $m[1]] ?? '');
                            if ($k !== '') {
                                $attrs[$k][$v] = true;
                            }
                        }
                    }
                    $abstract[$sku] = $attrs;
                }
            } elseif ($stem === 'product_concrete') {
                foreach ($rows as $row) {
                    $c = trim($row['concrete_sku'] ?? '');
                    $a = trim($row['abstract_sku'] ?? '');
                    if ($c === '') {
                        continue;
                    }
                    $concreteSeen[$c] = true;
                    if ($a !== '') {
                        $concreteOf[$a][] = $c;
                    }
                    foreach ($header as $col) {
                        if (preg_match('~^attribute_key_(\d+)$~', $col, $m) === 1 && $a !== '') {
                            $k = trim($row[$col] ?? '');
                            $v = trim($row['value_' . $m[1]] ?? '');
                            if ($k !== '') {
                                $abstract[$a][$k][$v] = true;
                            }
                        }
                    }
                }
            } elseif ($stem === 'product_stock') {
                foreach ($rows as $row) {
                    $c = trim($row['concrete_sku'] ?? '');
                    if ($c === '') {
                        continue;
                    }
                    $qty = (int) trim((string) ($row['quantity'] ?? '0'));
                    $never = in_array(strtolower(trim((string) ($row['is_never_out_of_stock'] ?? ''))), ['1', 'true', 'yes'], true);
                    $stock[$c] = ($stock[$c] ?? false) || $qty > 0 || $never;
                }
            } elseif ($stem === 'category') {
                foreach ($rows as $row) {
                    $k = trim($row['category_key'] ?? '');
                    if ($k !== '') {
                        $categories[$k] = true;
                    }
                }
            } elseif ($stem === 'product_attribute_key' || $stem === 'product_management_attribute') {
                foreach ($rows as $row) {
                    $k = trim($row['key'] ?? ($row['attribute_key'] ?? ''));
                    if ($k !== '') {
                        $attributeKeys[$k] = true;
                    }
                }
            } elseif ($stem === 'cms_block') {
                foreach ($rows as $row) {
                    $k = trim($row['block_key'] ?? '');
                    if ($k !== '') {
                        $blocks[$k] = in_array(strtolower(trim((string) ($row['active'] ?? '1'))), ['1', 'true', 'yes'], true);
                    }
                }
            } elseif ($stem === 'customer') {
                foreach ($rows as $row) {
                    $e = strtolower(trim($row['email'] ?? ''));
                    if ($e !== '') {
                        $customers[$e] = true;
                    }
                }
            }
            if (in_array($stem, ['cms_block', 'content_banner', 'glossary', 'category', 'navigation_node', 'product_abstract'], true)) {
                foreach ($rows as $row) {
                    foreach ($row as $cell) {
                        $cell = trim((string) $cell);
                        if ($cell !== '' && strlen($cell) < 400) {
                            $text[] = $cell;
                        }
                    }
                }
            }
            // Checkout wording lives in the delivery/payment entities' own name columns, not in
            // content rows: a brief quoting "DHL Standard" is satisfied by shipment.csv.
            foreach (['shipment' => ['name', 'carrier'], 'shipment_type' => ['name'], 'payment_method' => ['payment_method_name']][$stem] ?? [] as $col) {
                foreach ($rows as $row) {
                    $cell = trim((string) ($row[$col] ?? ''));
                    if ($cell !== '') {
                        $text[] = $cell;
                    }
                }
            }
        }
    }
    $haystack = "\n" . implode("\n", $text) . "\n";
    $findings = [];
    $add = static function (string $id, string $kind, string $what, string $detail) use (&$findings): void {
        $findings[] = ['beat' => $id, 'group' => $kind, 'subject' => $what, 'detail' => $detail];
    };
    foreach ($beats as $id => $sc) {
        foreach ($sc['products'] as $sku) {
            $isAbstract = isset($abstract[$sku]);
            if (!$isAbstract && !isset($concreteSeen[$sku])) {
                $add($id, 'productMissing', $sku, 'the needs list names it, no product row carries this SKU');
                continue;
            }
            $concretes = $isAbstract ? ($concreteOf[$sku] ?? []) : [$sku];
            $buyable = false;
            foreach ($concretes as $c) {
                if ($stock[$c] ?? false) {
                    $buyable = true;
                    break;
                }
            }
            if ($concretes !== [] && !$buyable) {
                $add($id, 'productOutOfStock', $sku, 'every variant has zero stock — the story dead-ends at add-to-basket');
            }
        }
        foreach ($sc['categories'] as $key) {
            if (!isset($categories[$key])) {
                $add($id, 'categoryMissing', $key, 'the demo browses it, no category row carries this key');
            }
        }
        foreach ($sc['facets'] as $facet) {
            if (!isset($attributeKeys[$facet])) {
                $add($id, 'facetMissing', $facet, 'the demo filters on it, no attribute key is declared');
                continue;
            }
            if ($sc['products'] === []) {
                continue;
            }
            $values = [];
            foreach ($sc['products'] as $sku) {
                foreach (array_keys($abstract[$sku][$facet] ?? []) as $v) {
                    if ($v !== '') {
                        $values[$v] = true;
                    }
                }
            }
            if (count($values) < 2) {
                $add($id, 'facetDoesNotNarrow', $facet, 'the beat\'s own products carry ' . (count($values) === 1 ? 'one value (' . implode('', array_keys($values)) . ')' : 'no value') . ' — the filter shows nothing to choose between');
            }
        }
        foreach ($sc['blocks'] as $key) {
            if (!isset($blocks[$key])) {
                $add($id, 'blockMissing', $key, 'the demo shows it, no cms_block row carries this key');
            } elseif ($blocks[$key] === false) {
                $add($id, 'blockInactive', $key, 'the block exists but is not active — it renders nothing');
            }
        }
        foreach ($sc['persona'] as $who) {
            $email = strtolower(trim($who));
            if (str_contains($email, '@') && !isset($customers[$email])) {
                $add($id, 'personaMissing', $who, 'the beat is told as this actor, no customer row carries the address');
            }
        }
        foreach ($sc['wording'] as $phrase) {
            if ($phrase !== '' && !str_contains($haystack, $phrase)) {
                $add($id, 'wordingMissing', $phrase, 'quoted in the brief, not present verbatim in any content row (CMS, glossary, category, navigation, product, shipment/payment method names) — a paraphrase of a named string counts as a finding');
            }
        }
    }
    $skipped = [];
    foreach ($beats as $id => $sc) {
        foreach ($sc['skipped'] ?? [] as $s) {
            $skipped[] = ['beat' => $id] + $s;
        }
    }

    return ['findings' => $findings, 'beats' => array_keys($beats), 'skipped' => $skipped, 'errors' => []];
}

/**
 * Generic report for the coverage and consistency checks: same envelope as validate_report, plus
 * the check's own discovery counters so a clean verdict says what it looked at (a check that read
 * nothing then shows zero counters instead of a plain clean result).
 *
 * @param list<array<string,mixed>> $findings
 * @param array<string,mixed> $context
 */
function validate_report_check(string $check, array $findings, array $context, bool $gating, int $cap = 200): int
{
    $total = count($findings);
    $exit = $total === 0 ? 0 : ($gating ? 2 : 1);
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : ($gating ? 'error' : 'warning'),
        'check' => $check,
        'findingCount' => $total,
        'findings' => array_slice($findings, 0, $cap),
    ] + $context + ['errors' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * A terminal log as `script` writes it, reduced to the text a reader sees: ANSI/OSC sequences and
 * other control characters removed, `\r` progress rewrites split into their own segments, BuildKit
 * redraw frames (`[+] Building …` and their `=> …` step lines, except `=> ERROR`) dropped, and
 * consecutive repeats collapsed. Each segment keeps the line number of the physical line it came
 * from, so a finding points into the raw file.
 *
 * @return list<array{line: int, text: string}>
 */
function validate_clean_log(string $raw): array
{
    $clean = [];
    $previous = null;
    foreach (explode("\n", $raw) as $index => $line) {
        $line = (string) preg_replace(
            ['/\e\[[0-?]*[ -\/]*[@-~]/', '/\e\][^\a\e]*(?:\a|\e\\\\)?/', '/\e[()][0-9A-Za-z]/', '/\e[@-Z\\\\-_=>78]/', '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'],
            '',
            rtrim($line, "\r")
        );
        foreach (explode("\r", $line) as $segment) {
            $segment = rtrim($segment);
            if (trim($segment) === '' || preg_match('/^\s*\[\+\]\s/', $segment) === 1 || (preg_match('/^\s*=>\s/', $segment) === 1 && stripos($segment, 'ERROR') === false)) {
                continue;
            }
            if ($segment === $previous) {
                continue;
            }
            $previous = $segment;
            $clean[] = ['line' => $index + 1, 'text' => $segment];
        }
    }

    return $clean;
}

/**
 * The signatures `boot-log` reads, per kind. `environment`: a limit of the machine or of the way the
 * command was run — the developer acts, a project edit fixes none of them. `failure`: the project's
 * own boot or import failed. `success`, `demodataRan`, `demodataSkipped`, `finished`: the state of
 * the run.
 *
 * @return array<string, array<string, string>>
 */
function validate_boot_log_signatures(): array
{
    return [
        'environment' => [
            'port is already allocated' => '/port is already allocated|address already in use/i',
            'composer authentication or rate limit' => '/could not authenticate against github\.com|api rate limit exceeded/i',
            'no space left on device' => '/no space left on device/i',
            'out of memory (exit 137)' => '/\bcode:?\s*137\b|oomkilled/i',
            'no TTY for the wrapped command' => '/tcgetattr\/ioctl|operation not supported on socket|the input device is not a tty|failed to get console/i',
            'Docker daemon not reachable' => '/cannot connect to the docker daemon/i',
        ],
        'failure' => [
            'Overall Import status: Failed' => '/overall\s+import\s+status:\s*failed/i',
            'Import status: Failed' => '/(?<!overall )import\s+status:\s*failed/i',
            'Aborted' => '/\baborted\b/i',
            'SQLSTATE' => '/sqlstate\[/i',
            'Fatal error' => '/\bfatal error\b/i',
            'Parse error' => '/\bparse error\b/i',
            'non-zero exit code' => '/\bexit code:?\s*[1-9]/i',
            'Could not find' => '/could not find/i',
            'Product with SKU … not found' => '/product with sku .* not found/i',
            'not found in permanent storage' => '/not found in permanent storage/i',
            'timeout (exceeded the timeout / In Process.php)' => '/exceeded the timeout|in process\.php/i',
            'Cannot find module' => '/cannot find module/i',
        ],
        'success' => ['Overall Import status: Successful' => '/overall\s+import\s+status:\s*(successful|ok)\b/i'],
        'importFinished' => ['import command finished (compact format)' => '/^\s*command\s+import-demodata\b.*\((?!in progress)[^)]*\d[^)]*\)\s*$/i'],
        'demodataRan' => ['demo data section' => '/loading demo data for|^\s*section demodata\b|starting import with/i'],
        'demodataSkipped' => ['[LOADED]' => '/\[loaded\]/i'],
        'finished' => ['install finished' => '/\binstall\b.*\bfinished in\b/i'],
    ];
}

/**
 * `boot-log` — the verdict of a `docker/sdk up` or `reset` log: green, project failure,
 * environment limit or incomplete, with the lines that decided it. `tail` holds the last 15
 * cleaned lines for `incomplete` (no line decided it), else it is empty.
 *
 * @return array{verdict: string, reason: string, demodata: string, importStatus: ?string, lines: int, findings: list<array{line: int, kind: string, signature: string, text: string}>, tail: list<array{line: int, text: string}>}
 */
function validate_boot_log(string $path, bool $demodataLoaded): array
{
    $lines = validate_clean_log((string) file_get_contents($path));
    $found = [];
    $state = ['success' => 0, 'importFinished' => 0, 'demodataRan' => 0, 'demodataSkipped' => 0, 'finished' => 0];
    foreach ($lines as $line) {
        foreach (validate_boot_log_signatures() as $kind => $signatures) {
            foreach ($signatures as $name => $regex) {
                if (preg_match($regex, $line['text']) !== 1) {
                    continue;
                }
                if (isset($state[$kind])) {
                    $state[$kind]++;
                    continue 2;
                }
                $found[] = ['line' => $line['line'], 'kind' => $kind, 'signature' => $name, 'text' => mb_strimwidth(trim($line['text']), 0, 200, '…')];
                continue 3;
            }
        }
    }
    $failures = array_values(array_filter($found, static fn (array $f): bool => $f['kind'] === 'failure'));
    $environment = array_values(array_filter($found, static fn (array $f): bool => $f['kind'] === 'environment'));
    $importStatus = $state['success'] > 0 ? 'Successful' : null;
    foreach ($failures as $f) {
        if ($f['signature'] === 'Overall Import status: Failed') {
            $importStatus = 'Failed';
        }
    }
    $demodata = $state['demodataRan'] > 0 ? 'ran' : ($state['demodataSkipped'] > 0 ? 'skipped ([LOADED])' : 'not reached');

    [$verdict, $reason] = match (true) {
        $lines === [] => ['environment limit', 'the log is empty: the wrapped command did not run (a script/pty problem, or `script` around a command that needs no TTY)'],
        $environment !== [] => ['environment limit', 'an environment signature: ' . implode(', ', array_unique(array_column($environment, 'signature')))],
        $failures !== [] => ['project failure', 'a failure signature: ' . implode(', ', array_unique(array_column($failures, 'signature')))],
        $demodata === 'ran' && $importStatus === 'Successful' => ['green', 'Overall Import status: Successful, the demo data section ran, no failure signature'],
        $demodata === 'ran' && $state['importFinished'] > 0 && $state['finished'] > 0 => ['green', 'compact log format: the demo data import command finished, the install finished, no failure signature'],
        $demodata === 'ran' => ['incomplete', 'the demo data section started and the log ends without an Overall Import status: the run stopped, or still runs — read the tail'],
        $demodata === 'skipped ([LOADED])' && $demodataLoaded && $state['finished'] > 0 => ['green', 'the demo data section was skipped ([LOADED]) on a database that --demodata-loaded declares complete, and the install finished'],
        $demodata === 'skipped ([LOADED])' => ['project failure', 'the demo data section was skipped ([LOADED]): after a partial or aborted boot the database holds no complete import — re-initialize (clean-data) and boot again'],
        default => ['incomplete', 'the log ends before the demo data section: the run stopped, or still runs — read the tail'],
    };
    $tail = [];
    if ($verdict === 'incomplete') {
        foreach (array_slice($lines, -15) as $line) {
            $tail[] = ['line' => $line['line'], 'text' => mb_strimwidth(trim($line['text']), 0, 200, '…')];
        }
    }

    return ['verdict' => $verdict, 'reason' => $reason, 'demodata' => $demodata, 'importStatus' => $importStatus, 'lines' => count($lines), 'findings' => $found, 'tail' => $tail];
}

/**
 * The pitfalls.md entries for the log, through the project-starter-wizard lookup. Null when that
 * script is not installed beside this one.
 *
 * @return array{count: int, entries: list<array{section: string, line: int, text: string}>}|null
 */
function validate_boot_log_pitfalls(string $path, int $cap): ?array
{
    $script = dirname(__DIR__, 2) . '/project-starter-wizard/scripts/pitfalls.php';
    if (!is_file($script)) {
        return null;
    }
    require_once $script;
    $matches = pf_match(pf_load(PF_FILE), validate_clean_log((string) file_get_contents($path)));
    $entries = [];
    foreach (array_slice($matches, 0, $cap) as $match) {
        $entries[] = ['section' => $match['section'], 'line' => $match['at']['line'] ?? 0, 'text' => pf_plain($match['entry']['text'])];
    }

    return ['count' => count($matches), 'entries' => $entries];
}

/**
 * boot-log report: the validate.php envelope plus the verdict. Exit 0 green, 2 project failure,
 * environment limit or incomplete (the `verdict` field tells them apart), 2 with `errors` when the
 * log is missing.
 *
 * @param array{verdict: string, reason: string, demodata: string, importStatus: ?string, lines: int, findings: list<array<string, mixed>>, tail: list<array<string, mixed>>} $result
 * @param array{count: int, entries: list<array<string, mixed>>}|null $pitfalls
 */
function validate_report_boot_log(string $path, array $result, ?array $pitfalls, int $cap): int
{
    $exit = $result['verdict'] === 'green' ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'boot-log',
        'verdict' => $result['verdict'],
        'reason' => $result['reason'],
        'log' => $path,
        'demodata' => $result['demodata'],
        'importStatus' => $result['importStatus'],
        'findingCount' => count($result['findings']),
        'findings' => $cap === 0 ? $result['findings'] : array_slice($result['findings'], 0, $cap),
        'tail' => $result['tail'],
        'pitfallCount' => $pitfalls['count'] ?? null,
        'pitfalls' => $pitfalls['entries'] ?? 'not available: project-starter-wizard/scripts/pitfalls.php is not installed',
        'errors' => [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    exit(validate_cli($argv));
}

/**
 * @param list<string> $argv
 */
function validate_cli(array $argv): int
{
    $check = $argv[1] ?? '';
    $args = array_slice($argv, 1);
    if (in_array('--help', $args, true)) {
        $named = array_values(array_filter($args, static fn (string $a): bool => $a !== '--help'));

        return validate_help($named[0] ?? null);
    }
    $opts = validate_parse_opts(array_slice($argv, 2));
    validate_quiet(isset($opts['quiet']));
    if ($opts['_unknown'] !== []) {
        return validate_report(2, $check, [], ['unknown option ' . implode(', ', $opts['_unknown']), "Run `validate.php --help {$check}` for the options of the check."]);
    }

    try {
        switch ($check) {
            case 'refs':
                $files = $opts['_pos'] ?? [];
                $columns = $opts['column'] ?? [];
                if ($files === [] || $columns === []) {
                    return validate_report(2, 'refs', [], ['usage: validate.php refs <file>... --column C [--column C2] (--in a,b,c | --ref-file F --ref-column K) [--split ,] [--composite]']);
                }
                if (isset($opts['composite'])) {
                    $refFile = $opts['ref-file'] ?? '';
                    $refColumns = $opts['ref-column'] ?? [];
                    if ($refFile === '' || count($refColumns) !== count($columns)) {
                        return validate_report(2, 'refs', [], ['usage: refs <file> --column C1 --column C2 --ref-file F --ref-column K1 --ref-column K2 --composite  (equal # of --column and --ref-column; the tuple must exist in the ref file)']);
                    }
                    $findings = validate_refs_composite(validate_read_csv($files[0]), $columns, validate_ref_tuples($refFile, $refColumns));

                    return validate_report($findings === [] ? 0 : 2, 'refs', $findings);
                }
                $allowed = isset($opts['in']) ? explode(',', $opts['in']) : validate_ref_from_file($opts);
                if ($allowed === null) {
                    return validate_report(2, 'refs', [], ['usage: validate.php refs <file>... --column C [--column C2] (--in a,b,c | --ref-file F --ref-column K) [--split ,] [--composite]']);
                }
                // Multi-file: apply each column only to files that HAVE it, so a heterogeneous
                // batch (a.csv has `key`, b.csv has `attribute_key`) doesn't fail on the cross-product.
                // A column present in NO file is still a finding (typo protection — never a silent pass).
                $findings = [];
                $columnSeen = array_fill_keys($columns, false);
                foreach ($files as $f) {
                    $fdata = validate_read_csv($f);
                    $present = array_values(array_filter($columns, static fn (string $c): bool => in_array($c, $fdata['header'], true)));
                    foreach ($present as $c) {
                        $columnSeen[$c] = true;
                    }
                    foreach (validate_refs($fdata, $present, $allowed, $opts['split'] ?? null) as $fd) {
                        $fd['file'] = $f;
                        $findings[] = $fd;
                    }
                }
                foreach ($columnSeen as $c => $seen) {
                    if (!$seen) {
                        $findings[] = ['row' => 'header', 'column' => $c, 'value' => 'MISSING COLUMN (absent from every file)'];
                    }
                }

                return validate_report($findings === [] ? 0 : 2, 'refs', $findings);

            case 'required':
                $file = $opts['_pos'][0] ?? '';
                $columns = $opts['column'] ?? [];
                if ($file === '' || $columns === []) {
                    return validate_report(2, 'required', [], ['usage: validate.php required <file> --column C [--column C2]']);
                }
                $findings = validate_required(validate_read_csv($file), $columns);

                return validate_report($findings === [] ? 0 : 2, 'required', $findings);

            case 'unique':
                $file = $opts['_pos'][0] ?? '';
                $column = $opts['column'][0] ?? '';
                if ($file === '' || $column === '') {
                    return validate_report(2, 'unique', [], ['usage: validate.php unique <file> --column C']);
                }
                $findings = validate_unique(validate_read_csv($file), $column);

                return validate_report($findings === [] ? 0 : 2, 'unique', $findings);

            case 'absent':
                $files = $opts['_pos'] ?? [];
                $strings = $opts['string'] ?? [];
                if ($files === [] || $strings === []) {
                    return validate_report(2, 'absent', [], ['usage: validate.php absent <file-or-dir> [<path2>...] --string S [--string S2]  (directories are recursed)']);
                }
                $findings = validate_absent($files, $strings);

                return validate_report($findings === [] ? 0 : 2, 'absent', $findings);

            case 'paths':
                $file = $opts['_pos'][0] ?? '';
                $base = $opts['base'] ?? '.';
                if ($file === '') {
                    return validate_report(2, 'paths', [], ['usage: validate.php paths <import-config.yml> [--base dir]']);
                }
                $findings = validate_paths($file, $base);

                return validate_report($findings === [] ? 0 : 2, 'paths', $findings);

            case 'preflight':
                $file = $opts['_pos'][0] ?? '';
                $base = $opts['base'] ?? '.';
                if ($file === '') {
                    return validate_report(2, 'preflight', [], ['usage: validate.php preflight <import-config.yml> [--base dir] [--locales a,b] [--baseline <previous-preflight.json>]']);
                }
                $result = validate_preflight($file, $base, validate_locale_opt($opts));
                if (isset($opts['baseline']) && $opts['baseline'] !== '') {
                    $result = validate_preflight_apply_baseline($result, (string) $opts['baseline']);
                }

                return validate_report_preflight($result);

            case 'manifest-diff':
                $oldYml = $opts['_pos'][0] ?? '';
                $newYml = $opts['_pos'][1] ?? '';
                $base = $opts['base'] ?? '.';
                if ($oldYml === '' || $newYml === '') {
                    return validate_report(2, 'manifest-diff', [], ['usage: validate.php manifest-diff <reference.yml> <new.yml> [--base dir]']);
                }

                return validate_report_manifest_diff(validate_manifest_diff($oldYml, $newYml, $base));

            case 'product-refs':
                $dir = $opts['_pos'][0] ?? '';
                $keepFrom = $opts['keep-from'] ?? [];
                $keepIn = isset($opts['keep-in'])
                    ? array_values(array_filter(array_map('trim', explode(',', $opts['keep-in'])), static fn (string $v): bool => $v !== ''))
                    : [];
                if ($dir === '' || ($keepFrom === [] && $keepIn === [])) {
                    return validate_report(2, 'product-refs', [], ['usage: validate.php product-refs <dir> (--keep-from <file>:<column> | --keep-in a,b,c)... [--pattern n1,n2] [--list-suffix _skus] [--exclude <substr>]... [--exclude-column <col>]...']);
                }
                $patterns = isset($opts['pattern'])
                    ? array_values(array_filter(array_map('trim', explode(',', $opts['pattern'])), static fn (string $v): bool => $v !== ''))
                    : ['sku', 'abstract_sku', 'concrete_sku', 'product_sku', 'product'];
                $kept = validate_build_kept_set($keepFrom, $keepIn);
                $files = validate_discover_csvs($dir, $opts['exclude'] ?? []);
                $result = validate_product_refs($files, $kept, $patterns, $opts['list-suffix'] ?? '_skus', $opts['exclude-column'] ?? []);

                return validate_report_product_refs($result);

            case 'manifest-refs':
                $file = $opts['_pos'][0] ?? '';
                $base = $opts['base'] ?? '.';
                if ($file === '') {
                    return validate_report(2, 'manifest-refs', [], ['usage: validate.php manifest-refs <import-config.yml> [--base dir]  (sweeps the whole FK graph by column-name convention; reports orphaned references)']);
                }

                return validate_report_manifest_refs(validate_manifest_refs($file, $base));

            case 'orphan-files':
                $pos = $opts['_pos'] ?? [];
                $base = $opts['base'] ?? '.';
                if (count($pos) < 2) {
                    return validate_report(2, 'orphan-files', [], ['usage: validate.php orphan-files <import-config.yml> <root-dir> [<root2>...] [--base dir]  (lists CSVs under the roots that no manifest source references)']);
                }

                return validate_report_orphan_files(validate_orphan_files($pos[0], array_slice($pos, 1), $base));

            case 'threshold-glossary':
                $file = $opts['_pos'][0] ?? '';
                $base = $opts['base'] ?? '.';
                $locales = validate_locale_opt($opts);
                if ($file === '' || $locales === []) {
                    return validate_report(2, 'threshold-glossary', [], ['usage: validate.php threshold-glossary <import-config.yml> --locales a,b [--base dir]  (asserts each Sales-Order-Threshold row\'s derived message key resolves in every project locale\'s glossary)']);
                }

                return validate_report_threshold_glossary(validate_threshold_glossary($file, $base, $locales));

            case 'gate':
                $base = $opts['base'] ?? '.';
                $manifests = $opts['_pos'] ?? [];
                $baseline = $opts['baseline'] ?? null;
                if ($baseline === null) {
                    foreach (['.ai-dev/gate-baseline.json', '.ai-dev/preflight-baseline.json'] as $auto) {
                        if (is_file(rtrim($base, '/') . '/' . $auto)) {
                            $baseline = rtrim($base, '/') . '/' . $auto;
                            break;
                        }
                    }
                }
                $roots = isset($opts['root']) ? (array) $opts['root'] : [];
                $save = isset($opts['save']) && is_string($opts['save']) && $opts['save'] !== '' ? $opts['save'] : null;
                if ($save !== null && $baseline !== null && realpath($save) !== false && realpath($save) === realpath($baseline)) {
                    $baseline = null;
                }
                $scope = isset($opts['scope']) ? (string) $opts['scope'] : null;
                if ($scope !== null && !in_array($scope, validate_gate_scopes(), true)) {
                    return validate_report(2, 'gate', [], ["gate --scope: unknown scope '{$scope}' (known: " . implode(', ', validate_gate_scopes()) . ')']);
                }

                return validate_report_gate(validate_gate($manifests, $base, validate_locale_opt($opts), $baseline, $roots, isset($opts['strict']), $scope), $save);

            case 'inventory':
                $file = $opts['_pos'][0] ?? '';
                $base = $opts['base'] ?? '.';
                if ($file === '' && is_string($opts['classify'] ?? null) && preg_match('/\.ya?ml$/i', $opts['classify']) === 1) {
                    // `inventory --classify <manifest>`: the value is the manifest, the evidence file is the default.
                    $file = $opts['classify'];
                    $opts['classify'] = '';
                }
                if ($file === '') {
                    $found = validate_discover_manifests($base);
                    $file = $found[0] ?? '';
                }
                if ($file === '') {
                    return validate_report(2, 'inventory', [], ['usage: validate.php inventory [<import-config.yml>] [--base dir] [--plain]  (every manifest source with entity, row count and a text sample — classify each project / generic-plumbing / demo-leftover before `done`)']);
                }

                if (isset($opts['classify'])) {
                    $evidence = (string) ($opts['classify'] !== '' ? $opts['classify'] : '.ai-dev/evidence/project-data.md');
                    if (!is_file($evidence)) {
                        return validate_report(2, 'inventory', [], ["inventory --classify: cannot read {$evidence}"]);
                    }
                    $inv = validate_inventory($file, $base);

                    return validate_report_check('inventory', validate_inventory_classes($inv, (string) file_get_contents($evidence)), ['classify' => $evidence, 'sourceCount' => count($inv)], true);
                }

                return validate_report_inventory(validate_inventory($file, $base), isset($opts['plain']));

            case 'sku-coverage':
                $file = $opts['_pos'][0] ?? '';
                $base = $opts['base'] ?? '.';
                if ($file === '') {
                    $found = validate_discover_manifests($base);
                    $file = $found[0] ?? '';
                }
                if ($file === '') {
                    return validate_report(2, 'sku-coverage', [], ['usage: validate.php sku-coverage [<import-config.yml>] [--base dir]  (SKUs missing from a catalogue file their peers are in)']);
                }

                return validate_report_sku_coverage(validate_sku_coverage($file, $base));

            case 'import-order':
                [$manifests, , ] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'import-order', [], ['usage: validate.php import-order [<import-config.yml>...] [--base dir]  (an action must not precede an action it depends on — merchant-relationship after merchant, cms-slot-block after cms-block, …)']);
                }
                $findings = [];
                foreach ($manifests as $manifest) {
                    foreach (validate_preflight_order(validate_manifest_entries($manifest, $opts['base'] ?? '.')) as $f) {
                        $findings[] = ['manifest' => $manifest] + $f;
                    }
                }

                return validate_report_check('import-order', $findings, ['manifests' => $manifests], true);

            case 'store-coverage':
                [$manifests, , $stores] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'store-coverage', [], ['usage: validate.php store-coverage [<import-config.yml>...] [--base dir] [--stores a,b]  (a declared store with zero rows where other stores have rows)']);
                }
                $findings = [];
                $sources = 0;
                foreach ($manifests as $manifest) {
                    $r = validate_store_coverage($manifest, $opts['base'] ?? '.', $stores);
                    $findings = array_merge($findings, $r['findings']);
                    $sources += $r['sources'];
                }

                return validate_report_check('store-coverage', $findings, ['stores' => $stores, 'sourcesChecked' => $sources], false);

            case 'locale-coverage':
                [$manifests, $locales, ] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'locale-coverage', [], ['usage: validate.php locale-coverage [<import-config.yml>...] [--base dir] [--locales a,b]  (a project locale with zero rows where other locales have rows)']);
                }
                $findings = [];
                $sources = 0;
                foreach ($manifests as $manifest) {
                    $r = validate_locale_coverage($manifest, $opts['base'] ?? '.', $locales);
                    $findings = array_merge($findings, $r['findings']);
                    $sources += $r['sources'];
                }

                return validate_report_check('locale-coverage', $findings, ['locales' => $locales, 'sourcesChecked' => $sources], false);

            case 'translation-coverage':
                $base = $opts['base'] ?? '.';
                $from = $opts['from'] ?? '';
                $to = $opts['to'] ?? '';
                if ($from === '' || $to === '' || $from === $to) {
                    return validate_report(2, 'translation-coverage', [], ['usage: validate.php translation-coverage --from <locale> --to <locale> [<import-config.yml>|<dir>...] [--base dir]  (rows whose <base>.<to> cell is identical to its <base>.<from> cell = untranslated text in a translated column)']);
                }
                $files = [];
                foreach (($opts['_pos'] ?? []) as $pos) {
                    if (is_dir($pos)) {
                        $files = array_merge($files, validate_discover_csvs($pos, $opts['exclude'] ?? ['/vendor/']));
                    } elseif (strtolower(pathinfo($pos, PATHINFO_EXTENSION)) === 'csv') {
                        $files[] = $pos;
                    } else {
                        $files = array_merge($files, array_column(validate_project_sources($pos, $base), 'file'));
                    }
                }
                if ($files === []) {
                    foreach (validate_discover_manifests($base) as $manifest) {
                        $files = array_merge($files, array_column(validate_project_sources($manifest, $base), 'file'));
                    }
                }
                $files = array_values(array_unique($files));
                sort($files);
                if ($files === []) {
                    return validate_report(2, 'translation-coverage', [], ['translation-coverage: no CSV found (give a manifest, a directory or CSV paths)']);
                }
                $tc = validate_translation_coverage($files, (string) $from, (string) $to);
                $preserve = isset($opts['preserve']) && is_file((string) $opts['preserve']) ? array_values(array_filter(array_map('trim', file((string) $opts['preserve']) ?: []), static fn (string $v): bool => $v !== '')) : [];
                $gd = validate_glossary_diff($files, (string) $from, (string) $to, $preserve);
                $tc['findings'] = array_merge($tc['findings'], $gd['findings']);
                $tc['columnsCompared'] += $gd['compared'];
                if ($tc['columnsCompared'] === 0) {
                    return validate_report(2, 'translation-coverage', [], ['translation-coverage: columnsCompared is 0, nothing was compared (no <base>.<from>/<base>.<to> column pair and no glossary.<from>.csv/glossary.<to>.csv pair among the files). This is not a pass.']);
                }

                return validate_report_check('translation-coverage', $tc['findings'], ['from' => $from, 'to' => $to, 'filesChecked' => $tc['filesChecked'], 'columnsCompared' => $tc['columnsCompared']], false);

            case 'duplicate-keys':
                [$manifests, , ] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'duplicate-keys', [], ['usage: validate.php duplicate-keys [<import-config.yml>...] [--base dir]  (the same primary key twice in one file; conflicting rows gate, byte-identical repeats are reported only)']);
                }
                $findings = [];
                $identical = [];
                $additive = [];
                $filesChecked = 0;
                foreach ($manifests as $manifest) {
                    $r = validate_duplicate_keys($manifest, $opts['base'] ?? '.');
                    $findings = array_merge($findings, $r['findings']);
                    $identical = array_merge($identical, $r['identical']);
                    $additive = array_merge($additive, $r['additive']);
                    $filesChecked += $r['filesChecked'];
                }

                return validate_report_check('duplicate-keys', $findings, ['additiveDuplicates' => $additive, 'identicalDuplicates' => $identical, 'filesChecked' => $filesChecked], true);

            case 'cms-block-store':
                [$manifests, , $stores] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'cms-block-store', [], ['usage: validate.php cms-block-store [<import-config.yml>...] [--base dir] [--stores a,b]  (an active block with no cms_block_store row renders nowhere; a slot bound to an unknown block aborts the import)']);
                }
                $findings = [];
                $twins = [];
                foreach ($manifests as $manifest) {
                    $r = validate_cms_block_store($manifest, $opts['base'] ?? '.', $stores);
                    $findings = array_merge($findings, $r['findings']);
                    $twins = array_merge($twins, $r['twins']);
                }

                return validate_report_check('cms-block-store', $findings, ['stores' => $stores, 'perStoreTwins' => $twins], true);

            case 'attribute-glossary':
                [$manifests, $locales, ] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'attribute-glossary', [], ['usage: validate.php attribute-glossary [<import-config.yml>...] [--base dir] [--locales a,b]  (every attribute_key needs a product.attribute.<key> glossary row per locale, else the PDP prints the raw key)']);
                }
                $findings = [];
                $keys = 0;
                foreach ($manifests as $manifest) {
                    $r = validate_attribute_glossary($manifest, $opts['base'] ?? '.', $locales);
                    $findings = array_merge($findings, $r['findings']);
                    $keys += $r['attributeKeys'];
                }

                return validate_report_check('attribute-glossary', $findings, ['locales' => $locales, 'attributeKeys' => $keys], false);

            case 'bundle-stock':
                [$manifests, , ] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'bundle-stock', [], ['usage: validate.php bundle-stock [<import-config.yml>...] [--base dir]  (a concrete a configurable-bundle slot offers must have stock, or the pick dead-ends)']);
                }
                $findings = [];
                $concretes = 0;
                foreach ($manifests as $manifest) {
                    $r = validate_bundle_stock($manifest, $opts['base'] ?? '.');
                    $findings = array_merge($findings, $r['findings']);
                    $concretes += $r['concretes'];
                }

                return validate_report_check('bundle-stock', $findings, ['concretesReachable' => $concretes], false);

            case 'tree-scope':
                [$manifests, , ] = validate_cli_manifest_context($opts, $opts['base'] ?? '.');
                if ($manifests === []) {
                    return validate_report(2, 'tree-scope', [], ['usage: validate.php tree-scope [<import-config.yml>...] [--base dir]  (every project source under ONE top-level directory below data/import/)']);
                }
                $ts = validate_tree_scope($manifests, $opts['base'] ?? '.');

                return validate_report_check('tree-scope', $ts['findings'], ['expected' => $ts['expected'], 'dirs' => $ts['dirs']], false);

            case 'demo-needs':
                $needsPath = $opts['_pos'][0] ?? ($opts['needs'] ?? '.ai-dev/demo-prep.md');
                $sBase = $opts['base'] ?? '.';
                if (!is_file($needsPath) && $needsPath[0] !== '/') {
                    $needsPath = rtrim($sBase, '/') . '/' . ltrim($needsPath, './');
                }
                [$manifests, , ] = validate_cli_manifest_context($opts, $sBase);
                if ($manifests === [] || !is_file($needsPath)) {
                    return validate_report(2, 'demo-needs', [], ['usage: validate.php demo-needs [<demo-prep.md>] [<import-config.yml>...] [--base dir]  (does the data support the demo: products exist and are buyable, categories and blocks exist, a named facet has something to narrow, the persona exists, quoted wording is present verbatim)']);
                }
                $sc = validate_demo_needs($needsPath, $manifests, $sBase);
                if ($sc['errors'] !== []) {
                    return validate_report(2, 'demo-needs', [], $sc['errors']);
                }

                return validate_report_check('demo-needs', $sc['findings'], ['needsFile' => $needsPath, 'beats' => $sc['beats'], 'skippedCount' => count($sc['skipped']), 'skipped' => $sc['skipped']], true);

            case 'boot-log':
                $log = $opts['_pos'][0] ?? '.ai-dev/boot.log';
                if (!is_file($log) || !is_readable($log)) {
                    return validate_report(2, 'boot-log', [], ["boot-log: cannot read {$log}", 'usage: validate.php boot-log [<log>] [--limit N] [--demodata-loaded]  (default .ai-dev/boot.log; .ai-dev/reset.log for a reset)']);
                }
                $cap = isset($opts['limit']) ? max(0, (int) $opts['limit']) : 20;

                return validate_report_boot_log($log, validate_boot_log($log, isset($opts['demodata-loaded'])), validate_boot_log_pitfalls($log, 3), $cap);

            case 'known-set':
                $base = $opts['base'] ?? '.';
                $manifest = $opts['manifest'] ?? ($opts['_pos'][0] ?? 'data/import/local/full_EU.yml');
                // The manifest path is relative to cwd; fall back to base/manifest so
                // `--base <repo-root>` also finds it when cwd is elsewhere.
                if (!is_file($manifest) && $manifest[0] !== '/') {
                    $manifest = rtrim($base, '/') . '/' . $manifest;
                }
                // Defaults resolve relative to THIS script, so known-set works from any cwd.
                $map = $opts['map'] ?? (dirname(__DIR__) . '/data/entity-map.yml');
                $skills = $opts['skills'] ?? dirname(__DIR__, 2);
                if (isset($opts['emit-map'])) {
                    $skeleton = validate_emit_map($manifest, $map, $base);
                    // --out writes the skeleton itself, so a diff review never needs a shell redirect.
                    $out = isset($opts['out']) && is_string($opts['out']) && $opts['out'] !== '' ? $opts['out'] : null;
                    if ($out === null) {
                        echo $skeleton;

                        return 0;
                    }
                    if (@file_put_contents($out, $skeleton) === false) {
                        return validate_report(2, 'known-set', [], ["known-set --emit-map: cannot write {$out}"]);
                    }
                    echo json_encode(['status' => 'ok', 'check' => 'known-set', 'emitMap' => $out, 'entities' => substr_count($skeleton, '- entity:')], JSON_UNESCAPED_SLASHES) . "\n";

                    return 0;
                }

                return validate_report_known_set(validate_known_set($manifest, $map, $skills, $base));

            case 'translation-targets':
            case 'locale-paths':
            case 'translation-done':
            case 'banner-locale-set':
                $base = $opts['base'] ?? '.';
                $locale = (string) ($opts['locale'] ?? '');
                $needsLocale = $check !== 'banner-locale-set';
                if ($needsLocale && $locale === '') {
                    return validate_report(2, $check, [], ["usage: validate.php {$check} --locale <locale> [<import-config.yml>|<dir>|<csv>...] [--base dir]" . ($check === 'translation-done' ? ' [--from en_US] [--preserve <file>]' : '') . ($check === 'locale-paths' ? ' [--referents] [--store S]' : '')]);
                }
                $files = validate_collect_files($opts['_pos'] ?? [], $base);
                if ($files === []) {
                    return validate_report(2, $check, [], ["{$check}: no CSV found (give a manifest, a directory or CSV paths)"]);
                }
                if ($check === 'translation-targets') {
                    $t = validate_translation_targets($files, $locale);

                    return validate_report_check($check, $t['unknown'], ['locale' => $locale, 'translate' => $t['translate'], 'never' => $t['never']], false);
                }
                if ($check === 'banner-locale-set') {
                    if (validate_files_of_stem($files, 'content_banner') === []) {
                        return validate_report(2, $check, [], ['banner-locale-set: no content_banner file among the sources — nothing compared']);
                    }

                    return validate_report_check($check, validate_banner_locale_set($files), ['filesChecked' => count($files)], true);
                }
                if ($check === 'locale-paths') {
                    if (isset($opts['referents'])) {
                        $r = validate_locale_referents($files, $locale, isset($opts['store']) ? (string) $opts['store'] : null);

                        return validate_report_check($check, $r['findings'], ['locale' => $locale, 'mode' => 'referents', 'manualRoutes' => $r['manualRoutes']], false);
                    }

                    return validate_report_check($check, validate_locale_paths($files, $locale), ['locale' => $locale, 'mode' => 'form'], true);
                }
                $preserve = isset($opts['preserve']) && is_file((string) $opts['preserve']) ? array_values(array_filter(array_map('trim', file((string) $opts['preserve']) ?: []), static fn (string $v): bool => $v !== '')) : [];
                $tdFrom = (string) ($opts['from'] ?? 'en_US');
                if (!validate_locale_present($files, $tdFrom)) {
                    return validate_report(2, $check, [], ["translation-done: no source rows or columns for --from {$tdFrom} (no glossary row and no <base>.{$tdFrom} column) — nothing compared"]);
                }

                return validate_report_check($check, validate_translation_done($files, $locale, (string) ($opts['from'] ?? 'en_US'), $preserve), ['locale' => $locale, 'from' => $opts['from'] ?? 'en_US'], true);

            case 'importer-hazard':
            case 'parent-refs':
                $base = $opts['base'] ?? '.';
                $manifests = $opts['_pos'] ?? [];
                if ($manifests === []) {
                    $manifests = validate_discover_manifests($base);
                }
                if ($manifests === []) {
                    return validate_report(2, $check, [], ["usage: validate.php {$check} [<import-config.yml>...] [--base dir] [--ref HEAD]" . ($check === 'parent-refs' ? ' [--all]' : '')]);
                }
                $ref = (string) ($opts['ref'] ?? 'HEAD');
                if (($check === 'importer-hazard' || !isset($opts['all'])) && !validate_git_ref_exists($base, $ref)) {
                    return validate_report(2, $check, [], ["{$check}: git cannot read the ref '{$ref}' in {$base} (no git repository, no commit, or no such ref) — nothing compared" . ($check === 'parent-refs' ? '; --all runs without git' : '')]);
                }
                $show = static fn (string $rel): ?string => validate_git_show($base, $ref, $rel);
                $entries = [];
                foreach ($manifests as $manifest) {
                    $entries = array_merge($entries, validate_manifest_entries($manifest, $base));
                }
                if ($check === 'importer-hazard') {
                    $srcs = array_map(static fn (array $e): array => ['entity' => $e['data_entity'], 'file' => $e['file']], $entries);

                    return validate_report_check($check, validate_importer_hazard($srcs, $base, $show), ['ref' => $ref], false);
                }
                $pr = validate_parent_refs($entries, $base, $show, isset($opts['all']));

                return validate_report_check($check, $pr['findings'], ['ref' => $ref, 'checked' => $pr['checked'], 'skipped' => $pr['skipped']], true);

            case 'business-screens':
                $base = rtrim((string) ($opts['base'] ?? '.'), '/');
                if (!is_dir($base . '/src')) {
                    return validate_report(2, $check, [], ["business-screens: {$base} has no src/ folder — not a project, nothing scanned"]);
                }
                $findings = [];
                $twig = glob($base . '/src/*/Yves') ?: [];
                $count = 0;
                foreach ($twig as $dir) {
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
                    foreach ($it as $f) {
                        if ($f->isFile() && strtolower($f->getExtension()) === 'twig') {
                            $count++;
                            $findings = array_merge($findings, validate_business_screens((string) file_get_contents($f->getPathname()), validate_relative_path($f->getPathname(), $base)));
                        }
                    }
                }
                $expander = false;
                foreach (glob($base . '/src/*/Zed/Customer/CustomerDependencyProvider.php') ?: [] as $dp) {
                    $expander = $expander || validate_php_registers((string) file_get_contents($dp), 'CustomerTransferCompanyUserExpanderPlugin');
                }
                if (!$expander) {
                    $findings[] = ['file' => 'src/*/Zed/Customer/CustomerDependencyProvider.php', 'line' => 0, 'token' => 'CustomerTransferCompanyUserExpanderPlugin not registered'];
                }

                return validate_report_check($check, $findings, ['twigFiles' => $count, 'expanderRegistered' => $expander], false);

            default:
                return validate_report(2, $check, [], validate_usage_lines());
        }
    } catch (Throwable $e) {
        return validate_report(2, $check, [], [$e->getMessage()]);
    }
}

/**
 * `--help` lists the checks, the output format and the exit codes; `--help <check>` prints the full
 * explanation of one check. Plain text, exit 0; an unknown check is a JSON error, exit 2.
 */
function validate_help(?string $check): int
{
    $texts = validate_help_texts();
    $usage = validate_usage_lines();
    if ($check === null) {
        echo implode("\n", $usage) . "\n\n" . $texts['_general'] . "\n\nRun `validate.php --help <check>` for the full explanation of one check.\n";

        return 0;
    }
    if ($check !== '_general' && isset($texts[$check])) {
        echo $texts[$check] . "\n";

        return 0;
    }
    foreach ($usage as $line) {
        if (str_starts_with($line, $check . ' ')) {
            echo $line . "\n";

            return 0;
        }
    }

    return validate_report(2, '--help', [], [sprintf("--help: unknown check '%s'", $check), $usage[0]]);
}

/**
 * @return list<string>
 */
function validate_usage_lines(): array
{
    return [
                    'usage: validate.php <gate|inventory|sku-coverage|preflight|paths|manifest-refs|threshold-glossary|orphan-files|refs|required|unique|absent|product-refs|manifest-diff|known-set|import-order|store-coverage|locale-coverage|translation-coverage|duplicate-keys|cms-block-store|attribute-glossary|bundle-stock|tree-scope|demo-needs|boot-log|translation-targets|locale-paths|translation-done|banner-locale-set|importer-hazard|business-screens|parent-refs> ...',
                    'import-order [<yml>...] [--base dir]  — an action must not precede an action it depends on (gating, not in gate)',
                    'store-coverage [<yml>...] [--base dir] [--stores a,b]  — a declared store with zero rows where other stores have rows (GATE, warning)',
                    'locale-coverage [<yml>...] [--base dir] [--locales a,b]  — a project locale with zero rows where other locales have rows (GATE, warning)',
                    'translation-coverage --from <locale> --to <locale> [--preserve <file>] [<yml>|<dir>|<csv>...]  — per-locale glossary files (glossary.<from>.csv vs glossary.<to>.csv, by key) too; exit 2 when nothing was compared; <base>.<to> cells identical to <base>.<from> (not in gate: it needs the two locales named)',
                    'duplicate-keys [<yml>...] [--base dir]  — the same primary key twice in one file; conflicting rows gate, identical repeats are reported only (GATE, gating)',
                    'cms-block-store [<yml>...] [--stores a,b]  — an active block with no cms_block_store row renders nowhere (GATE, gating)',
                    'attribute-glossary [<yml>...] [--locales a,b]  — every attribute_key needs product.attribute.<key> per locale (GATE, warning)',
                    'bundle-stock [<yml>...]  — every concrete a bundle slot offers must have stock (GATE, warning)',
                    'tree-scope [<yml>...]  — every project source under ONE top-level directory below data/import/ (GATE, warning)',
                    'demo-needs [<demo-prep.md>] [<yml>...] [--base dir]  — does the data support the demo: each named product exists and has a variant in stock, categories and blocks exist and are active, a named facet has more than one value among that beat\'s own products, the persona exists, and quoted wording is present verbatim in content rows or shipment/payment method names; a value that is not a SKU/key (prose) is listed under `skipped`, never a finding (not in gate: it needs a demo needs list)',
                    'gate [<import-config.yml> ...] [--locales a,b] [--base dir] [--baseline <gate-or-preflight.json>] [--root dir]... [--strict] [--scope define-stores] [--save <path>] [--quiet]  — one verdict over paths+preflight+manifest-refs+threshold-glossary+duplicate-keys+cms-block-store (gating), orphan-files (gating only with --strict) and sku-coverage+store-coverage+locale-coverage+attribute-glossary+bundle-stock+tree-scope (warnings); --scope define-stores defers the data rows of a removed store or locale and the threshold-glossary findings to project-data (counted, not gating); --save writes the report AFTER the run (the only safe way to capture a baseline — never `>`); auto-discovers the booted regions\' data/import/local/full_*.yml + the install recipe\'s --config manifests, the project locales, and .ai-dev/gate-baseline.json (else preflight-baseline.json)',
                    'translation-targets --locale <l> [<yml>|<dir>|<csv>...]  — each column of the files: display text to translate, key to leave alone, or unknown (listed as findings) (not in gate)',
                    'locale-paths --locale <l> [--referents] [--store S] [<yml>|<dir>|<csv>...]  — url.<l>/click_url.<l> cells and glossary path values start with /<lang>/ (gating); --referents: the locale is in locale_store and each page.* path has a cms_page url.<l> (warning)',
                    'translation-done --locale <l> [--from en_US] [--preserve <file>] [<yml>|<dir>|<csv>...]  — glossary, navigation_node, content_banner and cms_page carry the locale\'s label and URL columns, non-empty and not identical to the source (gating, not in gate)',
                    'banner-locale-set [<yml>|<dir>|<csv>...]  — per content_banner row and locale, title/subtitle/click_url/image_url/alt_text are all filled or all empty (gating, not in gate)',
                    'importer-hazard [<yml>...] [--ref HEAD] [--base dir]  — a changed template on an existing cms_block key, a block moved across slots or a deleted row, against the file at the git ref: the insert-only importers cannot apply it (warning, not in gate)',
                    'business-screens [--base dir]  — each business widget or route in src/*/Yves twig is inside an isCompanyUser / SeeCompanyMenuPermissionPlugin guard; the company-user expander is registered (warning, not in gate)',
                    'parent-refs [<yml>...] [--ref HEAD] [--all] [--base dir]  — generic-key relations (product-label-store -> product-label by name, stock-address -> stock, ...) for each parent file that differs from the git ref (gating, not in gate)',
                    'inventory [<yml>] [--plain] [--classify [<evidence.md>]]  — --classify: every source has a project|generic-plumbing|demo-leftover class line in the evidence file (default .ai-dev/evidence/project-data.md) and no demo-leftover stays (gating)',
                    'boot-log [<log>] [--limit N] [--demodata-loaded]  — the verdict of a docker/sdk up or reset log (default .ai-dev/boot.log): green, project failure, environment limit or incomplete, with the matching lines and the pitfalls.md entries (not in gate: it reads a log, not the import data)',
        'Help: --help (this list, the output format and exit codes) | --help <check> (full explanation and examples)',
    ];
}

/**
 * The manifest/locale/store context each of these subcommands needs, resolved the same way the gate
 * resolves it: positional manifests else the booted `full_*.yml`, and the locales/stores
 * discovered from those manifests unless `--locales` / `--stores` names them.
 *
 * @param array<string,mixed> $opts
 * @return array{0: list<string>, 1: list<string>, 2: list<string>}
 */
function validate_cli_manifest_context(array $opts, string $base): array
{
    $manifests = $opts['_pos'] ?? [];
    if ($manifests === []) {
        $manifests = validate_discover_manifests($base);
    }
    $entries = [];
    foreach ($manifests as $manifest) {
        $entries = array_merge($entries, validate_manifest_entries($manifest, $base));
    }
    $locales = validate_locale_opt($opts);
    if ($locales === []) {
        $locales = validate_discover_locales($entries);
    }
    $stores = isset($opts['stores']) && is_string($opts['stores'])
        ? array_values(array_filter(array_map('trim', explode(',', $opts['stores'])), static fn (string $v): bool => $v !== ''))
        : validate_discover_stores($entries);

    return [$manifests, $locales, $stores];
}

/**
 * @param array<string,mixed> $opts
 * @return list<string>|null
 */
function validate_ref_from_file(array $opts): ?array
{
    if (!isset($opts['ref-file'], $opts['ref-column'])) {
        return null;
    }
    $refColumn = is_array($opts['ref-column']) ? ($opts['ref-column'][0] ?? '') : $opts['ref-column'];
    $ref = validate_read_csv($opts['ref-file']);
    $values = [];
    foreach ($ref['rows'] as $row) {
        $v = $row[$refColumn] ?? '';
        if ($v !== '') {
            $values[$v] = true;
        }
    }

    return array_keys($values);
}

/**
 * Parse opts: repeatable flags (--column, --string) collect into lists; other
 * --key value pairs are scalars; bare args collect into $opts['_pos']. An option
 * that no check reads goes into $opts['_unknown'] (the CLI rejects it as a usage error).
 *
 * @param list<string> $args
 * @return array<string,mixed>
 */
function validate_parse_opts(array $args): array
{
    $repeatable = ['column' => true, 'string' => true, 'ref-column' => true, 'keep-from' => true, 'exclude' => true, 'exclude-column' => true, 'root' => true];
    $flags = ['quiet' => true, 'composite' => true, 'emit-map' => true, 'strict' => true, 'plain' => true, 'demodata-loaded' => true, 'referents' => true, 'all' => true]; // valueless boolean flags
    $scalars = array_fill_keys(['base', 'baseline', 'classify', 'from', 'in', 'keep-in', 'limit', 'list-suffix', 'locale', 'locales', 'manifest', 'map', 'needs', 'out', 'pattern', 'preserve', 'ref', 'ref-file', 'save', 'scope', 'skills', 'split', 'store', 'stores', 'to'], true);
    $opts = ['_pos' => [], '_unknown' => []];
    for ($i = 0; $i < count($args); $i++) {
        $arg = $args[$i];
        if (str_starts_with($arg, '--')) {
            $key = substr($arg, 2);
            if (isset($flags[$key])) {
                $opts[$key] = true;
            } elseif (isset($repeatable[$key])) {
                $opts[$key][] = $args[++$i] ?? '';
            } elseif (isset($scalars[$key])) {
                $opts[$key] = $args[++$i] ?? '';
            } else {
                $opts['_unknown'][] = $arg;
            }
        } else {
            $opts['_pos'][] = $arg;
        }
    }

    return $opts;
}

/**
 * Quiet-mode toggle (--quiet). Set once by the CLI; when on, validate_report
 * prints nothing and the caller relies on the exit code (0 clean / 2 findings).
 * Removes the need to pipe the JSON through another interpreter just to read it.
 */
function validate_quiet(?bool $set = null): bool
{
    static $quiet = false;
    if ($set !== null) {
        $quiet = $set;
    }

    return $quiet;
}

/**
 * @param list<array<string,mixed>> $findings
 * @param list<string> $errors
 */
function validate_report(int $exit, string $check, array $findings, array $errors = []): int
{
    if (validate_quiet()) {
        return $exit;
    }
    $status = $exit === 0 ? 'ok' : ($exit === 1 ? 'warning' : 'error');
    echo json_encode([
        'status' => $status,
        'check' => $check,
        'findingCount' => count($findings),
        'findings' => $findings,
        'errors' => $errors,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * product-refs report: same shape as validate_report plus a `columns` discovery
 * summary. findingCount is the TRUE orphan total even when the findings list is
 * capped (default 200) to stay token-light. Exit 2 if any orphan, else 0.
 *
 * @param array{findings: list<array{file:string,column:string,row:int,value:string}>, columns: list<array{file:string,column:string,list:bool,totalTokens:int,orphanTokens:int}>} $result
 */
function validate_report_product_refs(array $result, int $cap = 200): int
{
    $total = count($result['findings']);
    $exit = $total === 0 ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'product-refs',
        'findingCount' => $total,
        'findings' => array_slice($result['findings'], 0, $cap),
        'columns' => $result['columns'],
        'errors' => [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * preflight report: one grouped verdict. Exit 2 if any GATING group has a
 * problem; priceNetWarnings is informational (net-empty beside a present gross
 * is how the shipped gross-mode stores legitimately look) and never gates.
 *
 * @param array{sourcesChecked:int, unreadableSources:list<string>, urlDuplicates:list<array<string,mixed>>, searchableBlanks:list<array<string,mixed>>, priceMissing:list<array<string,mixed>>, priceNetWarnings:list<array<string,mixed>>, orderViolations:list<array<string,mixed>>} $result
 */
function validate_report_preflight(array $result): int
{
    $problems = validate_preflight_problem_count($result);
    $exit = $problems === 0 ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    $payload = validate_preflight_payload($result);
    if ($exit !== 0 || $payload['warningCount'] > 0) {
        $payload['help'] = 'validate.php --help preflight';
    }
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/** @param array<string,mixed> $result */
function validate_preflight_problem_count(array $result): int
{
    $problems = 0;
    foreach (validate_preflight_groups() as $group) {
        $problems += count((array) ($result[$group] ?? []));
    }

    return $problems;
}

/**
 * The preflight JSON body (shared by the CLI report and the gate).
 *
 * @param array<string,mixed> $result
 * @return array<string,mixed>
 */
function validate_preflight_payload(array $result): array
{
    $problems = validate_preflight_problem_count($result);
    $payload = [
        'status' => $problems === 0 ? 'ok' : 'error',
        'check' => 'preflight',
        'sourcesChecked' => $result['sourcesChecked'],
        'problemCount' => $problems,
        'warningCount' => count($result['priceNetWarnings']),
    ];
    foreach (validate_preflight_groups() as $group) {
        $payload[$group] = $result[$group] ?? [];
        if ($group === 'priceMissing') {
            $payload['priceNetWarnings'] = $result['priceNetWarnings'];
        }
    }
    $payload['errors'] = [];

    return $payload;
}

/**
 * @param array<string,mixed> $opts
 * @return list<string>
 */
function validate_locale_opt(array $opts): array
{
    if (!isset($opts['locales']) || !is_string($opts['locales'])) {
        return [];
    }

    return array_values(array_filter(array_map('trim', explode(',', $opts['locales'])), static fn (string $v): bool => $v !== ''));
}

/**
 * manifest-diff report: entities the reference imports but the new manifest does not
 * (`missing`, with source row counts to rank), and entities the new one adds. Exit 2
 * if anything is missing (the caller must classify each as intentional-drop vs must-keep).
 *
 * @param array{missing: list<array<string,mixed>>, added: list<array<string,mixed>>} $result
 */
function validate_report_manifest_diff(array $result): int
{
    $exit = $result['missing'] === [] ? 0 : 2;
    if (validate_quiet()) {
        return $exit;
    }
    echo json_encode([
        'status' => $exit === 0 ? 'ok' : 'error',
        'check' => 'manifest-diff',
        'missingCount' => count($result['missing']),
        'addedCount' => count($result['added']),
        'missing' => $result['missing'],
        'added' => $result['added'],
        'errors' => [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    return $exit;
}

/**
 * Help text for `--help <command>`.
 *
 * @return array<string, string>
 */
function validate_help_texts(): array
{
    return [
        'gate' => <<<'TXT'
`gate [<import-config.yml> …] [--locales a,b] [--base dir] [--baseline <gate-or-preflight.json>] [--root
dir]… [--strict] [--scope define-stores] [--save <path>] [--quiet]` — the close-out command: one call, one verdict. Runs `paths` +
`preflight` + `manifest-refs` + `threshold-glossary` + `duplicate-keys` + `cms-block-store` (gating),
`orphan-files` (gates only with `--strict`), and six warning-only checks over the active manifests and returns
`{status, gatingCount, warningCount, summary[], checks{…}}`; exit `0` clean, `2` any gating finding, `1`
warnings only. `--save <path>` writes the report itself after running and refuses when `baselineSafe` is false
— this is how the baseline is captured (`php <VALIDATE> gate --save .ai-dev/gate-baseline.json`), never
`gate > file`: the shell truncates the target before the gate runs, the gate reads its own empty baseline, and
saves a falsely clean report. Everything is auto-discovered when omitted: the manifests
(`data/import/local/full_<REGION>.yml` for every region `deploy.dev.yml` boots, plus every literal
`data:import --config=<path>` in `config/install/docker.yml` — the vendor payment configs), the project
locales (from the `locale-store` sources), the declared stores (from the `store` source — passed to every
manifest so a vendor config naming a removed store is caught), and the baseline (`.ai-dev/gate-baseline.json`,
else `.ai-dev/preflight-baseline.json`). `orphan-files` gates only under `--strict` (a fresh, un-consolidated
demoshop legitimately carries files no manifest imports); use `--strict` for the project-data consolidation
close-out and for `done`. A saved gate report is the baseline of choice — capture it on the untouched clone
with `gate --save .ai-dev/gate-baseline.json`, and only new findings gate across every gating check (the
shipped demoshop is not clean on `manifest-refs`/`threshold-glossary` either, which a preflight-only baseline
cannot suppress). Run this gate yourself before any `docker/sdk reset|clean-data|up|console data:import` and
stop on a gating finding. With a baseline on file, only gating findings the baseline does not hold count. The
baseline follows a moved file: a finding also matches a baseline finding with the same content after the
folder, the row or line number, the manifest and the file name after its first dot are removed. A renamed
store folder (`common/DE` → `common/XX`) and a glossary split per locale (`glossary.csv` →
`glossary.<locale>.csv`) keep their shipped findings out of the verdict; a new value in the moved file still
gates. Do not edit or classify the baseline by hand. With no baseline, any gating finding stops the rebuild verbs, and `data:import` proceeds (capture the baseline on
the untouched clone). For the rebuild verbs (`reset`/`clean-data`/`up`), trusted rebuilds (a demo clone, first
setup, or a recorded `standing_approval: { scope: rebuilds }`) run after a one-line announcement, a project
with real data gets one question, and before the third and every later rebuild the decision log gets `rebuild
#N: <why rung 1 cannot show it>`; the step report states the rebuild count. `console data:import` needs no
question: it is rung 1 of the ladder and stays cheap. Vendor-owned sources (`vendor/`) are exempt from the
project-data groups and checked for store references only; a vendor source absent on an un-booted clone (no
`vendor/` yet) is not a finding.

`--scope define-stores` (the close-out of define-stores, before project-data ran): these findings do not gate
and are counted as deferred to project-data — `preflight` `foreignLocaleColumns` and `foreignLocaleRows`,
`preflight` `undeclaredStore` in a file outside the directory of the store it names, and every
`threshold-glossary` finding. A finding in a store-definition source (`store.csv`, `locale_store.csv`,
`currency_store.csv`, `country_store.csv`, `default_locale_store.csv`, `store_context.csv`) and an
`undeclaredStore` finding inside the directory of its store (the directory to delete) still gate. The report
adds `deferredCount`, `deferred` (count per group) and, per check, `deferredFindings`; deferred findings make
the status `warning` (exit `1`). `gate` without `--scope` gates them all.

Example / flag note: `--baseline` takes a saved gate (or preflight) report — capture it with `--save`, never
a redirect — `validate gate --save .ai-dev/gate-baseline.json` on the untouched clone (the tool writes after
running and refuses when `baselineSafe` is false; `gate > file` truncates the target first, the gate reads its
own empty baseline and saves a falsely clean report). Then `validate gate --baseline
.ai-dev/gate-baseline.json` gates only new findings (`gate` also auto-discovers that path).
TXT,
        'preflight' => <<<'TXT'
`preflight <import-config.yml> [--base dir]` — the manifest-wide invariant sweep `gate` runs for you (call
it directly to drill into one manifest); one driver that auto-discovers and checks the boot-critical
invariants across every file the manifest imports, so you never enumerate files by hand. Reads the manifest's
`source:` list and, by column shape, bundles four checks: url.\<locale\> global uniqueness — cross-file,
like the real `spy_url` constraint (a product URL colliding with a category/merchant URL is caught; one dup
aborts the 30–60 min install; navigation-node sources are exempt — a nav node's url is a link *target*,
legitimately repeated across menus), is_searchable.\<locale\> non-blank (blank = silently unsearchable), price
completeness — gross-mode aware (a missing/`0` `value_gross`, or a missing net in a net-only file, is a hard
problem; a missing net *beside a present gross* is how the shipped gross-mode stores legitimately look →
reported under non-gating `priceNetWarnings`/`warningCount`), and base-before-relation import order
(`currency` before `currency-store`, `store` before every `*-store`, and every store-definition entry —
checked on its last occurrence — before the first product/category entity; a 3rd store's `locale-store`
appended after the catalog = a silently empty store). Also flags any manifest `source:` that doesn't exist.
`--baseline <previous-preflight.json>` suppresses findings already present in that report, also in a moved or
split file (the match of `gate`) — capture a
baseline on the untouched clone first, then only new findings gate (the shipped demoshop carries pre-existing
quirks that are not yours to fix). It also runs generate-mode required-shape checks (`shapeWarnings`):
`product-abstract` source has a `color_code` column (else 0 rows import silently), `visibility ∈
{PDP,PLP,Cart,∅}`, `product-abstract` imported with an `*approval-status` entity (else 0 search docs,
invisibly), `merchant-product-offer` accompanied by `merchant-product`, and `tax_set_name ⊆` the tax source.
Returns one grouped verdict (`problemCount`, then
`unreadableSources`/`urlDuplicates`/`searchableBlanks`/`priceMissing`/`foreignLocaleColumns`/`foreignLocaleRows`/`shapeWarnings`/`orderViolations`),
exit `2` if any. Plus these invariant groups (each imports without an error and surfaces only later; all
gating, all baseline-suppressible): `headerOnlySources` (a source with 0 data rows — the delete-vs-empty
decision was never made), `glossaryMultiLocale` (a `glossary` source carrying more than one `locale` —
glossary is one file per locale), `duplicateEntitySources` (one `data_entity` from several sources in the same
directory not distinguished by a store/locale token — the `<entity>.csv` + `<entity>_extra.csv` split),
`storeDirMismatch` (a source under a `<STORE>/` dir whose `store`/`store_name`/`included_store_names` name
another store — the `cp -r` seeding leftover that boots a silently half-empty store), `undeclaredStore` (a
store value not in the `store` source — a vendor config hardcoding a removed store aborts the reset after
the project import reported Successful; a JSON cell is also read: the `store`, `store_name`, `store_names`,
`stores`, `included_store_names` and `excluded_store_names` values at any depth, for example
`product_configuration.csv` `availableQuantity[].condition.store_name`, reported with `jsonKeys`),
`countryCodeMismatch` (an `*iso2*` column and the same name with `iso3` in one file whose codes in a row
name different countries, for example `country_iso2_code` AT beside `country_iso3_code` DEU; checked
against a built-in ISO 3166-1 table, case ignored), `countryCodeUnknown` (a code in such a column pair that
the table does not hold — the country lookup of the importer fails), `searchAttributeOverlap` (a key in both
`product_search_attribute_map` and `product_search_attribute` — every facet count exactly doubled),
`categoryTemplateUnknown` (`category.csv` `template_name` not in the category-template source — every
category then fails, then every abstract, three importers later, aborting the install),
`rootCategoryNotInMenu` (a root category with `is_in_menu` ≠ 1 — the category tree publishes `[]`),
`approvalStatusMissing` (an abstract SKU with no approval-status row — the publisher writes nothing,
silently), `priceNonInteger` (`value_gross`/`value_net`/`value_cost`/`amount`/`threshold` not an integer —
Spryker money is minor units; a decimal renders 100x wrong), `embeddedPathsMissing` (a path inside a CSV cell
— workflow XML, file assets — that does not exist; relative paths such as `file.csv`'s
`common/common/files/X.pdf` are resolved against the base dir, `data/import/` and the CSV's own directory, so
a relative asset reference is checked, never skipped; a value is a path only when it contains `/` or sits in
a `path`/`*_path` column, so a glossary key such as `sales_invoice.order_documents.pdf` or a `file_name`
label is not checked), `lineEndings` (a manifest CSV containing CRLF —
Python's `csv` writer default; the repo is LF and git flags it only at `add` time), `discountShipmentByName`
(a discount `decision_rule_query_string`/`collector_query_string` clause `shipment-method`/`shipment-carrier`
with a non-numeric value — both rules compare the numeric id, so `shipment-method = 'DHL Standard'` imports
and never applies), `categoryStoreIncomplete` (a store whose `category_store` rows name some child categories
but not others — `category-store` spreads the root's stores to children only when the root relation is first
created, so a category added on a later import gets no store row and its page shows 0 products; state every
category per store, included, excluded, or both lists empty = take the parent's stores). Shipment-price files
are exempt from the empty-or-`0` price rule (free shipment is a real value). Add `--locales
<pl_PL,uk_UA,en_US>` to also flag any `.<locale>` column or `locale` row value that isn't in the project's set
— the "a finished project carries only its own locales" check, across `data/import/` (the `absent` sweep
misses that tree). One exemption: `en_US` rows in a `glossary` source are never foreign — the en_US glossary
is the translator fallback layer every project imports (`project-data` adapt step 1), whichever locales the
stores serve. Use the individual checks below to drill into a specific file; `preflight` is the sweep that
replaces remembering to run each one everywhere.

Example / flag note: `preflight` / `manifest-diff` take a manifest yml — `validate preflight
data/import/local/full_EE.yml --base . --locales en_US,pl_PL,uk_UA`; `validate manifest-diff
data/import/local/full_EU.yml full_EE.yml --base .`.

Example / flag note: `--baseline` takes a saved gate (or preflight) report — capture it with `--save`, never
a redirect — `validate gate --save .ai-dev/gate-baseline.json` on the untouched clone (the tool writes after
running and refuses when `baselineSafe` is false; `gate > file` truncates the target first, the gate reads its
own empty baseline and saves a falsely clean report). Then `validate gate --baseline
.ai-dev/gate-baseline.json` gates only new findings (`gate` also auto-discovers that path).
TXT,
        'manifest-diff' => <<<'TXT'
`manifest-diff <reference.yml> <new.yml> [--base dir]` — diff the `data_entity` lists of two import
manifests. Reports `missing` (entities the reference/demo manifest imports that the new one does not — each
with its source row count so you can rank: rows ≈ product population → structural/required, rows ≪ →
opt-in demo garnish) and `added`. Exit `2` if anything is missing. This is the mechanical guard against
generate-mode silently dropping behavioural plumbing (e.g. `product-shipment-type`) — diff, then classify
every omission as intentional-content-drop or must-keep-structural.

Example / flag note: `preflight` / `manifest-diff` take a manifest yml — `validate preflight
data/import/local/full_EE.yml --base . --locales en_US,pl_PL,uk_UA`; `validate manifest-diff
data/import/local/full_EU.yml full_EE.yml --base .`.
TXT,
        'known-set' => <<<'TXT'
`known-set [<manifest>] [--base dir] [--map <entity-map.yml>] [--skills <dir>] [--emit-map [--out <path>]]`
— the maintainability gate: keep `data/entity-map.yml` honest against the shipped manifest, and keep record
counts out of the skills. Defaults resolve relative to the script, so it runs from any cwd (default manifest
`data/import/local/full_EU.yml`, default map `data/entity-map.yml`, default skills dir the plugin's
`skills/`). Reports and gates (exit `2`) on: a manifest entity missing from the map; a stale map row the
manifest no longer imports; a map `source` that isn't the file the manifest imports for that entity (or is
gone from disk); any `class: unclassified` row (an undecided entity blocks the boot by design); a `structural`
row with an empty `why`; and any bare record count (`N
rows|files|entities|products|blocks|labels|SKUs|docs|CSVs|nodes|keys|columns|attributes|categories`) in a
`.md` under the skills dir (a `0`/`~0` count or a `count-ok`-marked line is exempt). `--emit-map` regenerates
the map skeleton from the manifest, preserving the class/why of entities already classified and marking new
ones `unclassified` — a demo-data bump becomes a diff review, not a retype. It does not scan prose for stray
identifiers/paths — `paths` and `product-refs` own that against the real files, where a
`<placeholder>`-templated doc won't false-positive.

Example / flag note: `known-set` runs from any cwd on its defaults — `validate known-set --base <repo-root>`
(checks the map + the count gate); `validate known-set --emit-map --base <repo-root> --out
<scratchpad>/skeleton.yml` to regenerate the map skeleton for a diff review after a demo-data bump (`--out`
writes the file itself, like `gate --save`; without it the skeleton is printed — never a `>` redirect, and
never `/tmp`: use the session scratchpad).
TXT,
        'refs' => <<<'TXT'
`refs <file>... --column C [--column C2] (--in a,b,c | --ref-file F --ref-column K) [--split ,] [--composite]`
— every value in the column(s) must be in the reference set. A missing column is a finding, never a silent
pass. `--split` handles multi-value cells. Multi-file: pass several files — each column is checked only
against the files that have it (a heterogeneous batch where `a.csv` has `key` and `b.csv` has `attribute_key`
won't false-fail), and a column absent from every file is still flagged. (`--composite` uses the first file.)
`--composite` treats the columns as one tuple and checks it against the ref file's `--ref-column`s
(positional) — for cross-entity integrity. E.g. every `(merchant, store)` sold must exist in
`merchant_store`. Plain `refs` would wrongly pass if each part exists independently.

Example / flag note: `refs` reference set is `--in` OR `--ref-file`+`--ref-column` — `validate refs
offer_store.csv --column store --ref-file store.csv --ref-column name` (not `--in-file`).
TXT,
        'required' => <<<'TXT'
`required <file> --column C [--column C2]` — cells must be non-empty (e.g. `is_searchable.<locale>` — a
blank imports as silently unsearchable).
TXT,
        'unique' => <<<'TXT'
`unique <file> --column C` — no repeated values (empty cells ignored). E.g. `url.<locale>` — a duplicate
fails the import.
TXT,
        'absent' => <<<'TXT'
`absent <file-or-dir> [<path2>...] --string S [--string S2]` — none of the strings may appear (stale-literal
sweep). Directories are recursed, so `absent config/ src/Pyz --string DE` sweeps whole trees in one call. A
path resolving to nothing readable is a `CANNOT READ FILE` finding, never a silent pass. Triage tool, not an
absolute gate — scope a hard check to files that must be zero-hit (`CodeBucketConfig.php`,
`default_store.php`), classify the rest.
TXT,
        'paths' => <<<'TXT'
`paths <import-config.yml> [--base dir]` — every `source:` in the import config resolves to an existing
file.
TXT,
        'product-refs' => <<<'TXT'
`product-refs <dir> (--keep-from <file>:<column> | --keep-in a,b,c)... [--pattern n1,n2] [--list-suffix _skus]
[--exclude <substr>]... [--exclude-column <col>]...` — broad orphan scanner for a catalog reduction. Walks
every CSV under `<dir>`, auto-discovers each product-ref column (name in `--pattern`, default
`sku,abstract_sku,concrete_sku,product_sku,product`; plus any header carrying `sku` as an underscore token —
`sku_concrete`, `abstract_product_sku`, `alternative_product_concrete_sku`, …; plus any column ending in
`--list-suffix`, default `_skus`, treated as a comma-list), reports every token not in the kept union set
(`--keep-from` file:columns ∪ `--keep-in`). The JSON carries a `columns` coverage summary (a 100%-orphan
column is usually a non-product code, e.g. `product_option.sku`; `--exclude-column` it) and the orphan
`findings`. `--exclude <substr>` skips files not in the active manifest. Exit 2 on any orphan. The coverage
tool a catalog reduction needs (the reduce strategy in [[project-data]]).

Example / flag note: `product-refs` takes a directory + `--keep-from <file>:<column>` (not a manifest) —
`validate product-refs data/import/common --keep-from …/product_abstract.csv:abstract_sku`.
TXT,
        'manifest-refs' => <<<'TXT'
`manifest-refs <import-config.yml> [--base dir]` — orphan sweep across the manifest's distinctive-key
relations, in one command. By column-name convention it builds each key family's producer set from the entity
that defines it (`abstract_sku`←product-abstract, `concrete_sku`←product-concrete, `sku`←both,
`merchant_reference`←merchant, `product_offer_reference`←product-offer/merchant-product-offer,
`category_key`←category, `sales_unit_key`←product-measurement-sales-unit), then flags every consumer cell
with no producer. Reports `checked` families and `unchecked` ones (producer entity absent from the manifest
→ not validated, never a false orphan). Exit 2 on any orphan. `category_key` is list-valued — the abstract
importer `explode(',')`s it (`ProductAbstractWriterStep::getCategoryKeys()`), so a comma list is the shipped
way to put a product in a second category; the check splits that family on `,` and reports one finding per
unresolvable part, never per cell. Every other family stays single-value (splitting universally would mask
real orphans in columns whose values legitimately contain a comma). It is not the whole FK graph: it covers
only families whose column name is distinctive. Relations keyed on a generic column —
`product-label-store`→`product-label` by `name`, `stock-address`→`stock` by `warehouse_name`, etc. —
can't be represented without cross-entity false positives, so they are invisible here. Heuristic for the gap:
any file the project copied from a seeded demo dir whose parent set the project then replaced (labels, sales
units, warehouses, attributes) counts as unchecked until a targeted `refs --ref-file` against the project's
own parent passes. Run `manifest-refs` as the cheap first net, then `refs --ref-file` per replaced-parent
relation — don't treat a green `manifest-refs` as full referential integrity.
TXT,
        'duplicate-keys' => <<<'TXT'
`duplicate-keys <import-config.yml> [--base dir]` — gating: the same primary key written twice in one
source. Contradicting duplicates (two different values) gate; additive and identical ones are reported.
TXT,
        'cms-block-store' => <<<'TXT'
`cms-block-store <import-config.yml> [--base dir]` — gating: a CMS block visible in one store and not its
twin, which renders as an empty slot on exactly one storefront.
TXT,
        'orphan-files' => <<<'TXT'
`orphan-files <import-config.yml> <root-dir> [<root2>…] [--base dir]` — the complement of `paths`: lists
every import asset under the roots — every file type, not only CSV (state-machine XML, SSP PDFs; manifests,
READMEs and dotfiles are skipped) — that no manifest source references, counting paths embedded in CSV cells
as references (workflow.csv `definition`; `file.csv` `path`) — absolute `data/import/…` and relative
(`common/common/files/X.pdf`, resolved against the base dir, `data/import/` and the CSV's own directory), so a
referenced PDF is never declared an orphan. (A check limited to CSV files, or to absolute paths, would report
the workflow XML or the SSP PDFs as orphans, and deleting them breaks the install or leaves `file.csv`
dangling.) `paths` proves every source resolves to a file; `orphan-files` proves every file is a source.
Reports `onDisk`/`referenced` counts + the orphan `findings`; exit 2 on any orphan. The gate the project-data
"Consolidate & clean up" pass uses to prove the on-disk tree equals the active manifest.
TXT,
        'threshold-glossary' => <<<'TXT'
`threshold-glossary <import-config.yml> --locales a,b [--base dir]` — asserts every Sales-Order-Threshold
row's message key resolves in each project locale's glossary. The regular threshold (`data_entity:
sales-order-threshold`) builds its key at runtime from type+store+currency
(`sales-order-threshold.<type>.<store_lc>.<cur_lc>.message`) and looks it up unconditionally — the empty
`message_glossary_key` column is not an exemption. For every threshold row × locale, flags the (key, locale)
pairs missing from the manifest's `glossary` sources. Reports `thresholdRows`/`thresholdFiles`/`glossaryFiles`
so a `0` finding count from *no threshold file found* is visible, not falsely reassuring. Skips
`merchant-relationship-sales-order-threshold` (auto-generated, never glossary-seeded). Exit 2 on any miss.
Catches the green-boot-then-500-at-add-to-cart defect the boot itself won't surface (the [[project-data]]
threshold gate).
TXT,
        'sku-coverage' => <<<'TXT'
`sku-coverage <import-config.yml> [--base dir]` — the complement of `manifest-refs`: which files is a SKU
missing from? For every SKU (`abstract_sku`/`concrete_sku`/`sku` families across the manifest's catalogue
sources) it compares the set of files the SKU appears in against the modal set across all SKUs and reports the
files a SKU is absent from that its peers are in (a product added mid-project absent from
`merchant_product.csv` and `product_shipment_type.csv` → no "Sold by", "No shipping types available for this
product." — both invisible to every outbound check, both visible only on screen). Runs inside `gate` as a
WARNING (non-gating: a deliberately unassigned SKU is legitimate) — read the findings, don't wait for exit
2. Run it after every product add, standalone.

Example / flag note: `sku-coverage` / `inventory` take a manifest yml, like `preflight` — `validate
sku-coverage data/import/local/full_EU.yml --base .` after every product add; `validate inventory
data/import/local/full_EU.yml --base . --plain` → record it in the evidence file and classify every line
before `done`.
TXT,
        'translation-coverage' => <<<'TXT'
`translation-coverage --from <locale> --to <locale> [<import-config.yml>|<dir>|<csv>…] [--base dir]` —
untranslated text in a translated column: for every `<base>.<from>` column with a `<base>.<to>` twin, the rows
whose two cells are identical (non-empty, at least three letters) — an English copy left in a `.<to>` column
reads as translated to every other check. Not in `gate` (it needs the two locales named); run it after
`duplicate-columns` and again when the translation is claimed done. Per-locale glossary files
(`glossary.<from>.csv` against `glossary.<to>.csv`, joined by `key`) are compared too: a target value identical
to its source (after trim) is a finding unless its key or value is a line of the `--preserve <file>`; a source key with
no or an empty target value is a `missing` finding. `columnsCompared: 0`
(nothing could be compared) exits 2 — it is not a pass.
TXT,
        'inventory' => <<<'TXT'
`inventory <import-config.yml> [--base dir] [--plain] [--classify [<evidence.md>]]` — the semantic read every referential check skips.
One line per manifest source: `data_entity`, source path, row count, and a sample of its free-text values (the
first distinctive cells). This is the artifact the [[project-data]] consolidation pass records (in its
evidence file) and classifies `project` / `generic-plumbing` / `demo-leftover` before `done` — the sample
cells show, for example, another vertical's demo assets ("Example Asset A") that are still imported under a
green `gate --strict`. Not a gate, by design: project-data closes on the classified inventory, not on a green
gate alone. `--classify [<evidence.md>]` (default `.ai-dev/evidence/project-data.md`) checks that record:
every source needs a line that holds the source path as the inventory prints it (the path from the project root,
for example `data/import/common/common/glossary.csv`, not the file name alone) and its class: a table row
`| <path> | <class> |` whose class cell starts with the class word, or a list line `<path> — <class>` (`:`, `-`,
`—` or `->` between). The class word is `project`, `generic-plumbing` or `demo-leftover`; a cell or line with a
`?` is no class. A source classified `demo-leftover` is a finding while it is still in the manifest; exit 2 on a
finding. `--classify <manifest.yml>` reads the manifest and the default evidence file.

Example / flag note: `sku-coverage` / `inventory` take a manifest yml, like `preflight` — `validate
sku-coverage data/import/local/full_EU.yml --base .` after every product add; `validate inventory
data/import/local/full_EU.yml --base . --plain` → record it in the evidence file and classify every line
before `done`.
TXT,
        'boot-log' => <<<'TXT'
`boot-log [<log>] [--limit N] [--demodata-loaded]` — the verdict of a `docker/sdk up` or `docker/sdk reset`
log that `script` wrote (default `.ai-dev/boot.log`; `.ai-dev/reset.log` for a reset). The log is cleaned
before any match: ANSI and OSC sequences, BuildKit redraw frames (`[+] Building …` with their `=> …` lines,
`=> ERROR` lines kept) and `\r` progress rewrites, so a signature split by control sequences still matches.
One verdict:
- `green` (exit 0): the demo data section ran (`Loading demo data for …` / `Section demodata` / `Starting
  import with`), `Overall Import status: Successful` (or `OK`) — or, in the compact log format that prints
  no importer lines, the `Command import-demodata […] (<duration>)` line and `Install … finished in` —
  and no failure or environment signature.
- `project failure` (exit 2): `Overall Import status: Failed`, an importer's `Import status: Failed`,
  `Aborted`, `SQLSTATE[`, `Fatal error`, `Parse error`, a non-zero `exit code` (also after a success line),
  `Could not find`, `Product with SKU … not found`, `not found in permanent storage`, the timeout signature
  (`exceeded the timeout`, `In Process.php` — a `script`-wrapped run exits 0 even then), `Cannot find
  module`; or the demo data section skipped as `[LOADED]` (after a partial or aborted boot the database
  holds no complete import).
- `environment limit` (exit 2): an empty log; a port already allocated, composer authentication or the GitHub
  rate limit, no space left on device, exit 137 / OOM, no TTY (`tcgetattr/ioctl`, `failed to get console`),
  no Docker daemon. An environment signature decides over a failure signature: the failure is its consequence.
- `incomplete` (exit 2): the log ends before an import result, with no failure or environment signature (the
  run stopped, or still runs). `tail` holds the last 15 cleaned lines with their raw line numbers; for the
  other verdicts `tail` is empty.
`--demodata-loaded`: the database already holds a complete import from an earlier green boot (for example
`up -t` on a running stack); a `[LOADED]` skip is then green when the install finished. Output: the
validate.php envelope with `verdict`, `reason`, `demodata` (`ran` | `skipped ([LOADED])` | `not reached`),
`importStatus`, the matching lines as `findings` with the line number in the raw log (`--limit`, default
20, 0 = all; `findingCount` is the total), and up to three matching entries of
`project-starter-wizard/references/pitfalls.md` (`pitfallCount` is the total). Not part of `gate`.
TXT,
        'translation-targets' => <<<'TXT'
`translation-targets --locale <l> [<import-config.yml>|<dir>|<csv>…]` — lists every column to translate
(`translate`), every column to leave alone with the reason (`never`: `attribute_key_N.<l>`, the unsuffixed
`key`/`values` of `product_management_attribute`, `url.<l>`, link/image/class/code columns, `is_*` flags), and the columns it
cannot classify (`findings`, exit 1: decide by hand). Display labels with key-like names
(`key_translation.<l>`, `value_translations.<l>`, `key.<l>` of `product_search_attribute`) are `translate`.
TXT,
        'locale-paths' => <<<'TXT'
`locale-paths --locale <l> [<yml>|<dir>|<csv>…]` — every `url.<l>` / `click_url.<l>` cell and every glossary
path value (a value that starts with a single `/`, no spaces; `/assets/` exempt) starts with `/<lang>/`;
exit 2 on a finding. `--referents [--store S]` — the locale has a row in `locale_store.csv`, and each
glossary path value of a `page.*` key has a `cms_page.csv` `url.<l>` row (finding, exit 1); other routes are
listed as `manualRoutes` for a manual check.
TXT,
        'translation-done' => <<<'TXT'
`translation-done --locale <l> [--from en_US] [--preserve <file>] [<yml>|<dir>|<csv>…]` — the four files
carry the locale: glossary `translation` per key, `navigation_node` `title`/`url`, `content_banner`
`title`/`subtitle`/`click_url`/`image_url`/`alt_text`, `cms_page` `name`/`url`. Each cell is non-empty and, for
labels and URLs, not identical to the `--from` locale's cell. A file with the locale's columns but no `--from` column, or a `--from` column whose cells are all empty while the
locale's are filled, is a finding (not compared); an empty `--from` column falls back to `<base>.default`. A `label` navigation node needs no URL; a banner
row with the locale left fully empty passes. A `--from` locale with no rows or columns exits 2. `--preserve` names keys or source values (one per
line) left identical on purpose. A missing file or column is a finding. Exit 2 on a finding.
TXT,
        'banner-locale-set' => <<<'TXT'
`banner-locale-set [<yml>|<dir>|<csv>…]` — per `content_banner` row and locale, the five columns
(`title`, `subtitle`, `click_url`, `image_url`, `alt_text`) are all filled or all empty; a partial set fails the
import with `This value should not be blank`. A banner file with none of these columns, a camelCase column
(`imageUrl`, `altText`) and no `content_banner` file at all are exit 2 too.
TXT,
        'importer-hazard' => <<<'TXT'
`importer-hazard [<yml>…] [--ref HEAD] [--base dir]` — compares the `cms-block` and `cms-slot-block` sources
with their text at the git ref (default `HEAD`; a file not at the ref is new and clean). Findings: a changed
`template*` value on an existing block key (the importer is insert-only), a block moved to another slot (the
importer adds a second relation, the block renders twice), a deleted row. Exit 1 on a finding. Exit 2 when git
cannot read the ref (no repository, no such ref). The check sees only the difference to the ref: with the default
`HEAD` it covers uncommitted changes. After a commit, pass `--ref <the commit that was last imported>` (for
example the commit of the last green boot); a change committed since then is invisible with `HEAD`.
TXT,
        'business-screens' => <<<'TXT'
`business-screens [--base dir]` — scans `src/*/Yves/**/*.twig` for the business widgets and routes of
`match-reference-design/references/business-screens.md`; each must sit inside an `if` that names
`isCompanyUser` or `can('SeeCompanyMenuPermissionPlugin')` that a consumer cannot pass, or in the `else` of a
negated one. The template is read as Twig nodes (strings and comments skipped) with its `if`/`elseif`/`else` and
`for`/`else` structure. No guard: `not`, `== false`, `!= true`, `is empty`, `is not defined`, `or` with another
condition, a guard variable set to a constant. `|default(…)`, a ternary or a condition on a value read from the
widget is a finding with the note "check by hand". A macro counts where it is called; a guard variable set once
(`set showBusiness = isCompanyUser`) is read as its value, one set more than once is "check by hand". A widget fetched with `set w = findWidget('X')` counts where
`w` is printed or rendered. `set` tags and the widget's own templates are not a render. Also checks that
`CustomerTransferCompanyUserExpanderPlugin` is registered (`new …(` or `::class`, not a comment) in
`src/*/Zed/Customer/CustomerDependencyProvider.php`. Exit 1 on a finding, 2 when `--base` has no `src/`. A surface outside the list
needs a manual check.
TXT,
        'parent-refs' => <<<'TXT'
`parent-refs [<yml>…] [--ref HEAD] [--all] [--base dir]` — for each generic-key relation in the table
(`product_label_store` `name` -> `product_label` `name`, `warehouse_address`/`warehouse_store` `warehouse_name`
and `product_stock` `name` -> `warehouse` `name`, `product_management_attribute`/`product_search_attribute` `key`
-> `product_attribute_key` `attribute_key`) whose parent or child file differs from the git ref, every child
value must exist in the parent. A file with none of the relation's column names is a finding (not compared).
`--all` checks every relation and needs no git; without it, a ref git cannot read is exit 2. `checked` and `skipped` (with the reason) are in the output. Exit 2 on
an orphan.
TXT,
        '_general' => <<<'TXT'
Output: JSON `{status, check, findingCount, findings, errors}`, exit `0` clean, `1` warnings only (a
warning-only check such as `sku-coverage`, or `gate` with warnings and no gating finding), `2` on a gating
finding. An unknown option is a usage error: exit `2` with the option in `errors`. Add `--quiet` to branch
on the exit code alone. Run `php <path>/validate.php` with no arguments first
— it lists every check; the prose names only a subset of them.
TXT,
    ];
}

/**
 * CSV files named by positional arguments (a CSV, a directory or a manifest); with none, the project
 * sources of the discovered manifests.
 *
 * @param list<string> $pos
 * @return list<string>
 */
function validate_collect_files(array $pos, string $base): array
{
    $files = [];
    foreach ($pos as $p) {
        if (is_dir($p)) {
            $files = array_merge($files, validate_discover_csvs($p, ['/vendor/']));
        } elseif (strtolower(pathinfo($p, PATHINFO_EXTENSION)) === 'csv') {
            $files[] = $p;
        } else {
            $files = array_merge($files, array_column(validate_project_sources($p, $base), 'file'));
        }
    }
    if ($pos === []) {
        foreach (validate_discover_manifests($base) as $manifest) {
            $files = array_merge($files, array_column(validate_project_sources($manifest, $base), 'file'));
        }
    }
    $files = array_values(array_unique($files));
    sort($files);

    return $files;
}

/** Files whose basename is `<stem>.csv` or `<stem>.<anything>.csv`. @param list<string> $files @return list<string> */
function validate_files_of_stem(array $files, string $stem): array
{
    return array_values(array_filter($files, static fn (string $f): bool => preg_match('/^' . preg_quote($stem, '/') . '(\..+)?\.csv$/i', basename($f)) === 1));
}

/**
 * translation-targets — for each CSV column of `<base>.<locale>` (and the glossary `translation`
 * column), whether it is display text to translate or a key to leave alone.
 *
 * @param list<string> $files
 * @return array{translate: list<array<string,string>>, never: list<array<string,string>>, unknown: list<array<string,string>>}
 */
function validate_translation_targets(array $files, string $locale): array
{
    $out = ['translate' => [], 'never' => [], 'unknown' => []];
    $display = '/(^|[._-])(name|description|title|subtitle|content|alt_?text|alttext|text|label|placeholder|meta_title|meta_description|meta_keywords|translation|value_\d+|message)([._\d-]|$)/i';
    foreach ($files as $file) {
        $stem = strtolower(preg_replace('/(\.[A-Za-z]{2}_[A-Za-z]{2})?\.csv$/i', '', basename($file)) ?? '');
        $header = validate_read_csv($file)['header'];
        foreach ($header as $column) {
            $row = ['file' => $file, 'column' => $column];
            if ($column === 'translation' && $stem === 'glossary') {
                $out['translate'][] = $row + ['reason' => 'glossary text (path values: locale-paths)'];
                continue;
            }
            if ($stem === 'product_management_attribute' && in_array($column, ['key', 'values'], true)) {
                $out['never'][] = $row + ['reason' => 'unsuffixed machine code'];
                continue;
            }
            if (!str_ends_with($column, '.' . $locale)) {
                continue;
            }
            $base = substr($column, 0, -strlen('.' . $locale));
            if (preg_match('/^attribute_key_\d+$/', $base) === 1) {
                $out['never'][] = $row + ['reason' => 'machine key: must equal the unsuffixed attribute_key_N'];
            } elseif (($stem === 'product_management_attribute' && in_array($base, ['key_translation', 'value_translations'], true)) || ($stem === 'product_search_attribute' && $base === 'key')) {
                $out['translate'][] = $row + ['reason' => 'attribute display label'];
            } elseif (strtolower($base) === 'url') {
                $out['never'][] = $row + ['reason' => 'slug: re-point only (url-rebuild, CMS page), never translate'];
            } elseif (validate_translation_skip_base($base)) {
                $out['never'][] = $row + ['reason' => 'identical by design (key, url, image, code, class)'];
            } elseif (preg_match($display, $base) === 1) {
                $out['translate'][] = $row + ['reason' => 'display text'];
            } else {
                $out['unknown'][] = $row + ['reason' => 'unknown column family: decide by hand'];
            }
        }
    }

    return $out;
}

/** The glossary rows of one locale: a per-locale file, or the interleaved file filtered on `locale`. @param list<string> $files @return array<string,string> key => translation, or [] when no glossary file */
function validate_glossary_map(array $files, string $locale): ?array
{
    $map = null;
    foreach (validate_files_of_stem($files, 'glossary') as $file) {
        $data = validate_read_csv($file);
        $named = preg_match('/\.' . preg_quote($locale, '/') . '\.csv$/i', basename($file)) === 1;
        foreach ($data['rows'] as $row) {
            $rowLocale = $row['locale'] ?? '';
            if (!isset($row['key'])) {
                continue;
            }
            if ($rowLocale === $locale || ($rowLocale === '' && $named)) {
                $map[$row['key']] = $row['translation'] ?? '';
            } elseif ($map === null && $named) {
                $map = [];
            }
        }
        if ($named && $map === null) {
            $map = [];
        }
    }

    return $map;
}

/** Does this cell look like a path (not prose, not ASCII art)? */
function validate_is_path_value(string $v): bool
{
    return preg_match('~^/(?!/)\S*$~', $v) === 1 && !str_starts_with($v, '/assets/');
}

/**
 * locale-paths (form) — every `url.<locale>`/`click_url.<locale>` cell and every glossary path value
 * starts with `/<lang>/`.
 *
 * @param list<string> $files
 * @return list<array<string,string>>
 */
function validate_locale_paths(array $files, string $locale): array
{
    $lang = strtolower(substr($locale, 0, 2));
    // The language prefix is lower case: `/IT/` is the shape of a store prefix, not a locale prefix.
    $ok = static fn (string $v): bool => preg_match('~^/' . preg_quote($lang, '~') . '(/|$|[?#])~', $v) === 1;
    $findings = [];
    foreach (validate_glossary_map($files, $locale) ?? [] as $key => $value) {
        $trimmed = trim($value);
        if (validate_is_path_value($trimmed) && (!$ok($trimmed) || $trimmed !== $value)) {
            $findings[] = ['file' => 'glossary', 'where' => $key, 'value' => $value, 'expected' => $trimmed !== $value ? "/{$lang}/… without leading or trailing space" : "/{$lang}/"];
        }
    }
    foreach ($files as $file) {
        if (preg_match('/^glossary/i', basename($file)) === 1) {
            continue;
        }
        $data = validate_read_csv($file);
        foreach (['url.' . $locale, 'click_url.' . $locale] as $column) {
            if (!in_array($column, $data['header'], true)) {
                continue;
            }
            foreach ($data['rows'] as $i => $row) {
                $raw = $row[$column] ?? '';
                $v = trim($raw);
                if ($v === '' || preg_match('~^(https?:|mailto:|tel:|#)~i', $v) === 1 || str_starts_with($v, '/assets/') || ($ok($v) && $v === $raw)) {
                    continue;
                }
                $findings[] = ['file' => $file, 'where' => $column . ' row ' . ($i + 2), 'value' => $v, 'expected' => "/{$lang}/"];
            }
        }
    }

    return $findings;
}

/**
 * locale-paths --referents — the locale is served by the store, and each glossary path value of a
 * `page.*` key has a `cms_page` `url.<locale>` row. Other routes are returned as `manualRoutes`.
 *
 * @param list<string> $files
 * @return array{findings: list<array<string,string>>, manualRoutes: list<array<string,string>>}
 */
function validate_locale_referents(array $files, string $locale, ?string $store): array
{
    $findings = [];
    $stores = validate_files_of_stem($files, 'locale_store');
    $served = false;
    foreach ($stores as $file) {
        foreach (validate_read_csv($file)['rows'] as $row) {
            if (($row['locale_name'] ?? '') === $locale && ($store === null || ($row['store_name'] ?? '') === $store)) {
                $served = true;
            }
        }
    }
    if ($stores === []) {
        $findings[] = ['file' => 'locale_store', 'where' => 'source', 'value' => 'MISSING FILE', 'expected' => 'locale_store.csv among the sources'];
    } elseif (!$served) {
        $findings[] = ['file' => $stores[0], 'where' => 'locale_name', 'value' => $locale, 'expected' => 'a row for ' . ($store ?? 'a store')];
    }
    $pages = [];
    foreach (validate_files_of_stem($files, 'cms_page') as $file) {
        foreach (validate_read_csv($file)['rows'] as $row) {
            $v = trim($row['url.' . $locale] ?? '');
            if ($v !== '') {
                $pages[rtrim($v, '/')] = true;
            }
        }
    }
    $manual = [];
    foreach (validate_glossary_map($files, $locale) ?? [] as $key => $value) {
        if (!validate_is_path_value($value) || isset($pages[rtrim((string) preg_replace('~[?#].*$~', '', $value), '/')])) {
            continue;
        }
        if (str_starts_with($key, 'page.')) {
            $findings[] = ['file' => 'glossary', 'where' => $key, 'value' => $value, 'expected' => 'a cms_page url.' . $locale . ' row'];
        } else {
            $manual[] = ['where' => $key, 'value' => $value];
        }
    }

    return ['findings' => $findings, 'manualRoutes' => $manual];
}

/**
 * translation-done — the four link-bearing files carry the locale's label and URL columns,
 * non-empty and not identical to the source locale's.
 *
 * @param list<string> $files
 * @param list<string> $preserve keys or source values left identical on purpose
 * @return list<array<string,string>>
 */
function validate_translation_done(array $files, string $locale, string $from, array $preserve = []): array
{
    $findings = [];
    $keep = array_fill_keys($preserve, true);
    $letters = static fn (string $v): int => (int) preg_match_all('/\p{L}/u', validate_translatable_text($v));
    $target = validate_glossary_map($files, $locale);
    $source = validate_glossary_map($files, $from);
    if ($target === null) {
        $findings[] = ['file' => 'glossary.' . $locale . '.csv', 'where' => 'file', 'problem' => 'no glossary rows for the locale'];
    } else {
        foreach ($source ?? [] as $key => $sv) {
            $tv = $target[$key] ?? null;
            if ($tv === null || trim($tv) === '') {
                $findings[] = ['file' => 'glossary', 'where' => $key, 'problem' => 'empty or missing'];
            } elseif ($tv === $sv && !validate_is_path_value($sv) && $letters($sv) >= 3 && !isset($keep[$key]) && !isset($keep[$sv])) {
                $findings[] = ['file' => 'glossary', 'where' => $key, 'problem' => 'identical to ' . $from];
            }
        }
    }
    // stem => [column bases needing a value, bases that must also differ from the source]
    $plan = [
        'navigation_node' => [['title', 'url'], ['title', 'url']],
        'content_banner' => [validate_banner_bases(), ['title', 'subtitle', 'click_url', 'alt_text']],
        'cms_page' => [['name', 'url'], ['name', 'url']],
    ];
    foreach ($plan as $stem => [$bases, $differ]) {
        $found = validate_files_of_stem($files, $stem);
        if ($found === []) {
            $findings[] = ['file' => $stem . '.csv', 'where' => 'file', 'problem' => 'not among the sources'];
            continue;
        }
        foreach ($found as $file) {
            $data = validate_read_csv($file);
            // content_banner: a row with the locale left fully empty is allowed (banner-locale-set rule).
            $skipRow = [];
            if ($stem === 'content_banner') {
                foreach ($data['rows'] as $i => $row) {
                    $filled = array_filter($bases, static fn (string $b): bool => trim($row[$b . '.' . $locale] ?? '') !== '');
                    $skipRow[$i] = $filled === [];
                }
            }
            $differIn = array_values(array_filter($differ, static fn (string $b): bool => in_array($b . '.' . $locale, $data['header'], true)));
            $fromCols = array_filter($differIn, static fn (string $b): bool => in_array($b . '.' . $from, $data['header'], true));
            if ($differIn !== [] && $fromCols === []) {
                $findings[] = ['file' => $file, 'where' => implode(',', $differIn) . '.' . $from, 'problem' => "no {$from} column: not compared"];
            }
            // The source column of each base: `<base>.<from>`, or `<base>.default` when every `<from>` cell is empty
            // (the demo-shop banners keep the English text in `.default`).
            $srcCol = [];
            foreach ($bases as $b) {
                $srcCol[$b] = $b . '.' . $from;
            }
            $filled = static fn (string $col): bool => array_filter($data['rows'], static fn (array $r): bool => trim($r[$col] ?? '') !== '') !== [];
            foreach ($fromCols as $b) {
                if (!$filled($b . '.' . $from) && $filled($b . '.default')) {
                    $srcCol[$b] = $b . '.default';
                    continue;
                }
                if (!$filled($b . '.' . $from) && $filled($b . '.' . $locale)) { // a locale left out in both columns is allowed
                    $findings[] = ['file' => $file, 'where' => $b . '.' . $from, 'problem' => "every {$from} cell is empty: not compared"];
                }
            }
            foreach ($bases as $b) {
                $col = $b . '.' . $locale;
                if (!in_array($col, $data['header'], true)) {
                    $findings[] = ['file' => $file, 'where' => $col, 'problem' => 'MISSING COLUMN'];
                    continue;
                }
                foreach ($data['rows'] as $i => $row) {
                    $v = trim($row[$col] ?? '');
                    $sv = trim($row[$srcCol[$b]] ?? '');
                    if (($skipRow[$i] ?? false) || ($stem === 'navigation_node' && $b === 'url' && $v === '' && strtolower(trim($row['node_type'] ?? '')) === 'label')) {
                        continue; // a label node has no URL by design
                    }
                    if ($v === '') {
                        $findings[] = ['file' => $file, 'where' => $col . ' row ' . ($i + 2), 'problem' => 'empty'];
                    } elseif (in_array($b, $differ, true) && $v === $sv && ($b === 'title' || $b === 'subtitle' || $b === 'name' || $b === 'alt_text' ? $letters($v) >= 3 : validate_is_path_value($v)) && !isset($keep[$v])) {
                        $findings[] = ['file' => $file, 'where' => $col . ' row ' . ($i + 2), 'problem' => 'identical to ' . $from];
                    }
                }
            }
        }
    }

    return $findings;
}

/**
 * banner-locale-set — per content_banner row and locale, the five columns are all filled or all empty.
 *
 * @param list<string> $files
 * @return list<array<string,string|int>>
 */
function validate_banner_locale_set(array $files): array
{
    $bases = validate_banner_bases();
    $findings = [];
    foreach (validate_files_of_stem($files, 'content_banner') as $file) {
        $data = validate_read_csv($file);
        foreach (validate_banner_header_findings($file, $data['header']) as $f) {
            $findings[] = $f;
        }
        $locales = [];
        foreach ($data['header'] as $column) {
            if (preg_match('/^(?:' . implode('|', $bases) . ')\.(.+)$/', $column, $m) === 1) {
                $locales[$m[1]] = true;
            }
        }
        foreach ($data['rows'] as $i => $row) {
            foreach (array_keys($locales) as $loc) {
                $empty = [];
                foreach ($bases as $b) {
                    if (($row[$b . '.' . $loc] ?? '') === '') { // a space is a value for the importer (the demo shops use it)
                        $empty[] = $b;
                    }
                }
                if ($empty !== [] && count($empty) < count($bases)) {
                    $findings[] = ['file' => $file, 'row' => $i + 2, 'locale' => $loc, 'empty' => implode(',', $empty)];
                }
            }
        }
    }

    return $findings;
}

/** The per-locale columns of a content_banner row, as the importer and the demo shops name them. @return list<string> */
function validate_banner_bases(): array
{
    return ['title', 'subtitle', 'click_url', 'image_url', 'alt_text'];
}

/** A banner header with none of the importer columns, or with a camelCase name the importer does not read. @param list<string> $header @return list<array<string,string|int>> */
function validate_banner_header_findings(string $file, array $header): array
{
    $findings = [];
    $known = preg_grep('/^(?:' . implode('|', validate_banner_bases()) . ')\./', $header) ?: [];
    if ($known === []) {
        $findings[] = ['file' => $file, 'row' => 'header', 'locale' => '*', 'empty' => 'none of the columns ' . implode('/', validate_banner_bases()) . '.<locale> — nothing compared'];
    }
    foreach (preg_grep('/^(?:imageUrl|altText|clickUrl)\./', $header) ?: [] as $col) {
        $findings[] = ['file' => $file, 'row' => 'header', 'locale' => (string) substr($col, strpos($col, '.') + 1), 'empty' => "{$col} is not an importer column (image_url, alt_text, click_url)"];
    }

    return $findings;
}

/** Does any file carry the locale (a glossary row or a `<base>.<locale>` column)? @param list<string> $files */
function validate_locale_present(array $files, string $locale): bool
{
    if ((validate_glossary_map($files, $locale) ?? []) !== []) {
        return true;
    }
    foreach ($files as $file) {
        if (preg_match('/^glossary/i', basename($file)) === 1) {
            continue;
        }
        foreach (validate_read_csv($file)['header'] as $col) {
            if (str_ends_with($col, '.' . $locale)) {
                return true;
            }
        }
    }

    return false;
}

/** Does `<ref>` name a commit in the git repository at $base? */
function validate_git_ref_exists(string $base, string $ref): bool
{
    if ($ref === '' || str_starts_with($ref, '-')) {
        return false;
    }
    $proc = @proc_open(['git', '-C', $base, 'rev-parse', '--verify', '--quiet', $ref . '^{commit}'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return false;
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($proc) === 0;
}

/** `git show <ref>:./<path>` in $base (the path is relative to $base, also below the repository top); null when the file is not at that ref. */
function validate_git_show(string $base, string $ref, string $relPath): ?string
{
    $proc = @proc_open(['git', '-C', $base, 'show', $ref . ':./' . $relPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($proc) === 0 && is_string($out) ? $out : null;
}

/** Parse CSV text as validate_read_csv does. @return array{header: list<string>, rows: list<array<string,string>>} */
function validate_parse_csv_text(string $text): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'vcsv');
    file_put_contents($tmp, $text);
    try {
        return validate_read_csv($tmp);
    } finally {
        @unlink($tmp);
    }
}

/** First header name present among the candidates, else the first column. @param list<string> $header @param list<string> $candidates */
function validate_pick_column(array $header, array $candidates): string
{
    foreach ($candidates as $c) {
        if (in_array($c, $header, true)) {
            return $c;
        }
    }

    return $header[0] ?? '';
}

/**
 * importer-hazard — changes the insert-only CMS importers cannot apply: a changed template on an
 * existing block key, a block moved to another slot (a second relation), a deleted row.
 *
 * @param list<array{entity:string, file:string}> $sources
 * @param callable(string):?string $show returns the file text at the reference, by path relative to $base
 * @return list<array<string,string>>
 */
function validate_importer_hazard(array $sources, string $base, callable $show): array
{
    $findings = [];
    foreach ($sources as $src) {
        $stem = strtolower(preg_replace('/(\.[A-Za-z_]+)?\.csv$/i', '', basename($src['file'])) ?? '');
        $kind = in_array($src['entity'], ['cms-block', 'cms-slot-block'], true) ? $src['entity'] : str_replace('_', '-', $stem);
        if (!in_array($kind, ['cms-block', 'cms-slot-block'], true) || !is_file($src['file'])) {
            continue;
        }
        $rel = validate_relative_path($src['file'], $base);
        $old = $show($rel);
        if ($old === null) {
            continue; // not at the reference: a new file, every row is an insert
        }
        $was = validate_parse_csv_text($old);
        $now = validate_read_csv($src['file']);
        if ($kind === 'cms-block') {
            $key = validate_pick_column($now['header'], ['block_key', 'key', 'block_name']);
            $templates = array_values(array_filter($now['header'], static fn (string $h): bool => str_starts_with($h, 'template')));
            $nowRows = [];
            foreach ($now['rows'] as $r) {
                $nowRows[$r[$key] ?? ''] = $r;
            }
            foreach ($was['rows'] as $r) {
                $k = $r[$key] ?? '';
                if (!isset($nowRows[$k])) {
                    $findings[] = ['file' => $rel, 'key' => $k, 'hazard' => 'row deleted: the importer cannot delete (reset, or set active=0)'];
                    continue;
                }
                foreach ($templates as $t) {
                    if (($r[$t] ?? '') !== ($nowRows[$k][$t] ?? '')) {
                        $findings[] = ['file' => $rel, 'key' => $k, 'hazard' => "{$t} changed on an existing block_key: cms-block is insert-only (new block key, or reset)"];
                    }
                }
            }
            continue;
        }
        $slot = validate_pick_column($now['header'], ['slot_key', 'cms_slot_key', 'slot']);
        $block = validate_pick_column($now['header'], ['block_key', 'block']);
        $tpl = in_array('template_path', $now['header'], true) ? 'template_path' : '';
        $pair = static fn (array $r): string => ($tpl !== '' ? ($r[$tpl] ?? '') . '|' : '') . ($r[$slot] ?? '');
        $oldPairs = [];
        $newPairs = [];
        foreach ($was['rows'] as $r) {
            $oldPairs[$r[$block] ?? ''][$pair($r)] = true;
        }
        foreach ($now['rows'] as $r) {
            $newPairs[$r[$block] ?? ''][$pair($r)] = true;
        }
        foreach ($oldPairs as $b => $pairs) {
            foreach (array_keys($pairs) as $p) {
                if (!isset($newPairs[$b][$p])) {
                    $gained = array_diff_key($newPairs[$b] ?? [], $pairs);
                    $findings[] = ['file' => $rel, 'key' => (string) $b, 'hazard' => $gained !== []
                        ? "block moved from {$p} to " . array_key_first($gained) . ': cms-slot-block is add-only, the block renders in both slots'
                        : "relation {$p} deleted: the importer cannot delete (reset)"];
                }
            }
        }
    }

    return $findings;
}

/**
 * Generic-key parent relations: child entity, child column candidates, parent entity, parent column
 * candidates. The first candidate is the demo-shop name (b2b and b2c demo shops); the others are older names.
 *
 * @return list<array{0:string,1:list<string>,2:string,3:list<string>}>
 */
function validate_parent_relations(): array
{
    return [
        ['product-label-store', ['name', 'label_name', 'product_label_name'], 'product-label', ['name']],
        ['product-label-product-abstract', ['label_name', 'name', 'product_label_name'], 'product-label', ['name']],
        ['stock-address', ['warehouse_name', 'name'], 'stock', ['name']],
        ['stock-store', ['warehouse_name', 'name'], 'stock', ['name']],
        ['product-stock', ['name', 'warehouse_name'], 'stock', ['name']],
        ['product-management-attribute', ['key'], 'product-attribute-key', ['attribute_key', 'key']],
        ['product-search-attribute', ['key'], 'product-attribute-key', ['attribute_key', 'key']],
    ];
}

/**
 * parent-refs — for each relation in the table whose parent or child file differs from the reference
 * (or all of them), every child value must exist in the parent. A file with none of the column names of
 * the relation is a finding: the relation could not be compared.
 *
 * @param list<array{data_entity:string, file:string, exists:bool}> $entries
 * @param callable(string):?string $show file text at the reference
 * @return array{findings: list<array<string,string|int>>, checked: list<string>, skipped: list<string>}
 */
function validate_parent_refs(array $entries, string $base, callable $show, bool $all): array
{
    $byEntity = [];
    foreach ($entries as $e) {
        if ($e['exists'] && strtolower(pathinfo($e['file'], PATHINFO_EXTENSION)) === 'csv' && !validate_is_vendor_source($e['file'], $base)) {
            $byEntity[$e['data_entity']][] = $e['file'];
        }
    }
    $pick = static fn (array $header, array $candidates): ?string => array_values(array_intersect($candidates, $header))[0] ?? null;
    $values = static function (array $rows, string $col): array {
        $set = [];
        foreach ($rows as $r) {
            if (($r[$col] ?? '') !== '') {
                $set[$r[$col]] = true;
            }
        }

        return $set;
    };
    $changed = static function (string $file) use ($show, $base): bool {
        $old = $show(validate_relative_path($file, $base));

        return $old === null || validate_parse_csv_text($old)['rows'] !== validate_read_csv($file)['rows'];
    };
    $findings = [];
    $checked = [];
    $skipped = [];
    foreach (validate_parent_relations() as [$child, $childCols, $parent, $parentCols]) {
        $label = "{$child}." . $childCols[0] . " -> {$parent}." . $parentCols[0];
        if (!isset($byEntity[$child], $byEntity[$parent])) {
            $skipped[] = $label . ' (entity not in the manifest)';
            continue;
        }
        $parentSet = [];
        $parentOk = true;
        foreach ($byEntity[$parent] as $pf) {
            $d = validate_read_csv($pf);
            $col = $pick($d['header'], $parentCols);
            if ($col === null) {
                $findings[] = ['relation' => $label, 'file' => $pf, 'row' => 'header', 'value' => '', 'problem' => 'no column of: ' . implode(', ', $parentCols) . ' — not compared'];
                $parentOk = false;
                continue;
            }
            $parentSet += $values($d['rows'], $col);
        }
        if (!$parentOk) {
            continue;
        }
        if (!$all) {
            $any = false;
            foreach (array_merge($byEntity[$parent], $byEntity[$child]) as $f) {
                $any = $any || $changed($f);
            }
            if (!$any) {
                $skipped[] = $label . ' (parent and child unchanged)';
                continue;
            }
        }
        $checked[] = $label;
        foreach ($byEntity[$child] as $cf) {
            $d = validate_read_csv($cf);
            $col = $pick($d['header'], $childCols);
            if ($col === null) {
                $findings[] = ['relation' => $label, 'file' => $cf, 'row' => 'header', 'value' => '', 'problem' => 'no column of: ' . implode(', ', $childCols) . ' — not compared'];
                continue;
            }
            foreach ($d['rows'] as $i => $r) {
                $v = $r[$col] ?? '';
                if ($v !== '' && !isset($parentSet[$v])) {
                    $findings[] = ['relation' => $label, 'file' => $cf, 'row' => $i + 2, 'value' => $v];
                }
            }
        }
    }

    return ['findings' => $findings, 'checked' => $checked, 'skipped' => $skipped];
}

/** Widgets and routes of a business surface that a consumer must not see. */
function validate_business_tokens(): array
{
    return ['MenuItemCompanyWidget', 'BusinessOnBehalfStatusWidget', 'QuoteRequestCreateWidget', 'QuoteRequestCartWidget', 'QuoteApprovalWidget', 'ShoppingListNavigationMenuWidget', 'AddToShoppingListWidget', 'ShoppingListMenuItemWidget', "url('quick-order')", "url('quote-request')"];
}

/**
 * Twig nodes of a template: tags and prints with their inner text and offset. Comments are dropped;
 * a delimiter inside a string literal does not end a node.
 *
 * @return list<array{type: string, text: string, at: int}> type 'tag' or 'print'
 */
function validate_twig_nodes(string $text): array
{
    $nodes = [];
    $n = strlen($text);
    $i = 0;
    while ($i < $n && preg_match('/\{[%{#]/', $text, $m, PREG_OFFSET_CAPTURE, $i) === 1) {
        $start = $m[0][1];
        $kind = $text[$start + 1];
        if ($kind === '#') {
            $end = strpos($text, '#}', $start + 2);
            $i = $end === false ? $n : $end + 2;
            continue;
        }
        $close = $kind === '%' ? '%}' : '}}';
        $j = $start + 2;
        $quote = null;
        for (; $j < $n; $j++) {
            $c = $text[$j];
            if ($quote !== null) {
                if ($c === '\\') {
                    $j++;
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif (substr($text, $j, 2) === $close) {
                break;
            }
        }
        $inner = trim(substr($text, $start + 2, $j - $start - 2), " \t\r\n-~");
        $nodes[] = ['type' => $kind === '%' ? 'tag' : 'print', 'text' => $inner, 'at' => $start];
        $i = $j + 2;
    }

    return $nodes;
}

/** Split an expression at a top-level keyword (`or`, `and`), outside strings and brackets. @return list<string> */
function validate_twig_split(string $expr, string $word): array
{
    $parts = [];
    $depth = 0;
    $quote = null;
    $last = 0;
    $n = strlen($expr);
    for ($i = 0; $i < $n; $i++) {
        $c = $expr[$i];
        if ($quote !== null) {
            if ($c === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($c === '"' || $c === "'") {
            $quote = $c;
        } elseif ($c === '(' || $c === '[' || $c === '{') {
            $depth++;
        } elseif ($c === ')' || $c === ']' || $c === '}') {
            $depth--;
        } elseif ($depth === 0 && preg_match('/\G\s' . $word . '\s/', $expr, $m, 0, $i) === 1) {
            $parts[] = trim(substr($expr, $last, $i - $last));
            $i += strlen($m[0]) - 1;
            $last = $i + 1;
        }
    }
    $parts[] = trim(substr($expr, $last));

    return $parts;
}

/**
 * Does an `if` condition require the company user? 'pos' (only a company user reaches the branch),
 * 'neg' (only a consumer reaches it: the `else` requires the company user), 'none' (no guard) or
 * 'unknown' (names the guard in a shape this check cannot decide: check by hand).
 */
function validate_business_guard_kind(string $cond, bool $constant): string
{
    $cond = trim($cond);
    if (preg_match('/isCompanyUser|SeeCompanyMenuPermissionPlugin/', $cond) !== 1) {
        return 'none';
    }
    $or = validate_twig_split($cond, 'or');
    if (count($or) > 1) {
        $kinds = array_map(static fn (string $p): string => validate_business_guard_kind($p, $constant), $or);
        if (in_array('neg', $kinds, true)) {
            return 'neg';
        }
        if (in_array('unknown', $kinds, true)) {
            return 'unknown';
        }

        return array_unique($kinds) === ['pos'] ? 'pos' : 'none'; // `or` with another condition is no guard
    }
    $and = validate_twig_split($cond, 'and');
    if (count($and) > 1) {
        $kinds = array_map(static fn (string $p): string => validate_business_guard_kind($p, $constant), $and);
        if (in_array('pos', $kinds, true)) {
            return 'pos';
        }

        return in_array('unknown', $kinds, true) ? 'unknown' : 'none';
    }
    while (preg_match('/^\((.*)\)$/s', $cond, $m) === 1 && validate_twig_split($m[1], 'or') !== [] && substr_count($m[1], '(') === substr_count($m[1], ')')) {
        $cond = trim($m[1]);
    }
    if (preg_match('/^not\b\s*(.*)$/s', $cond, $m) === 1) {
        return ['pos' => 'neg', 'neg' => 'pos'][validate_business_guard_kind($m[1], $constant)] ?? validate_business_guard_kind($m[1], $constant);
    }
    if (preg_match('/^can\(\s*[\'"]SeeCompanyMenuPermissionPlugin[\'"]\s*\)$/', $cond) === 1) {
        return 'pos';
    }
    if (preg_match('/^((?:[\w]+\.)*)isCompanyUser\s*(.*)$/s', $cond, $m) !== 1) {
        return 'unknown';
    }
    if ($constant && $m[1] === '') {
        return 'none'; // a guard variable set to a constant in the same file
    }
    $rest = trim($m[2]);
    if ($rest === '' || preg_match('/^(?:==\s*(?:true|1)|!=\s*(?:false|0|null)|is\s+not\s+empty|is\s+not\s+null|is\s+same\s+as\s*\(\s*true\s*\))$/', $rest) === 1) {
        return 'pos';
    }
    if (preg_match('/^(?:==\s*(?:false|0|null)|!=\s*(?:true|1)|is\s+empty|is\s+null|is\s+not\s+defined|is\s+same\s+as\s*\(\s*false\s*\))$/', $rest) === 1) {
        return 'neg';
    }

    return 'unknown'; // `|default(true)`, a ternary, `in`, …
}

/**
 * business-screens — each business widget or route in a Yves Twig file is reached only in a branch that
 * requires the company user: an `if` on `isCompanyUser` or `can('SeeCompanyMenuPermissionPlugin')`, or the
 * `else` of a negated one. The template is read as nodes (strings and comments skipped) and the block
 * structure (`if`/`elseif`/`else`/`endif`, `for`/`else`/`endfor`) is tracked. A widget fetched into a variable
 * (`set w = findWidget('X')`) counts where the variable is printed or rendered. A guard this check cannot
 * decide is a finding with the note "check by hand".
 *
 * @return list<array{file:string, line:int, token:string, note?:string}>
 */
function validate_business_screens(string $twigText, string $file): array
{
    $nodes = validate_twig_nodes($twigText);
    $constant = false;
    foreach ($nodes as $node) {
        if ($node['type'] === 'tag' && preg_match('/^set\s+isCompanyUser\s*=\s*(?:true|1|\'1\'|"1")$/', $node['text']) === 1) {
            $constant = true;
        }
    }
    $path = str_replace('\\', '/', $file);
    $tokens = array_values(array_filter(validate_business_tokens(), static fn (string $t): bool => !(str_contains($path, '/' . $t . '/') || (str_starts_with($t, 'url(') && preg_match('~/Yves/\w+Widget/~', $path) === 1))));
    $tokensIn = static function (string $t) use ($tokens): array {
        $out = [];
        foreach ($tokens as $token) {
            $pos = 0;
            while (($at = strpos($t, $token, $pos)) !== false) {
                $pos = $at + strlen($token);
                $before = substr($t, 0, $at);
                if (str_ends_with($before, ':') || preg_match('/(?:molecule|atom|organism|template|view)\(\s*[\'"][^\'"]*[\'"]\s*,\s*[\'"]$/', $before) === 1 || preg_match('/findWidget\(\s*[\'"]$/', $before) === 1) {
                    continue;
                }
                $out[] = $token;
            }
        }

        return $out;
    };
    // Pre-pass: macros (a macro renders where it is called) and guard aliases (`set showBusiness = isCompanyUser`).
    $macros = [];
    $sets = [];
    $macro = null;
    foreach ($nodes as $node) {
        if ($node['type'] === 'tag' && preg_match('/^macro\s+(\w+)/', $node['text'], $mm) === 1) {
            $macro = $mm[1];
            $macros[$macro] = [];
            continue;
        }
        if ($node['type'] === 'tag' && str_starts_with($node['text'], 'endmacro')) {
            $macro = null;
            continue;
        }
        if ($macro !== null && !preg_match('/^(?:if|elseif|for|set)\b/', $node['text'])) {
            $macros[$macro] = array_merge($macros[$macro], $tokensIn($node['text']));
        }
        if ($node['type'] === 'tag' && preg_match('/^set\s+(\w+)\s*=\s*(.+)$/s', $node['text'], $mm) === 1) {
            $sets[$mm[1]][] = trim($mm[2]);
        }
    }
    $macros = array_filter($macros);
    $resolve = static function (string $cond) use ($sets): string {
        foreach ($sets as $var => $values) {
            if ($var === 'isCompanyUser' || preg_match('/(?<![.\w])' . preg_quote($var, '/') . '\b(?!\s*\()/', $cond) !== 1) {
                continue;
            }
            $guardish = array_filter($values, static fn (string $v): bool => preg_match('/isCompanyUser|SeeCompanyMenuPermissionPlugin/', $v) === 1);
            if ($guardish === []) {
                continue;
            }
            // Set once: the alias is its value. Set more than once: undecided (check by hand).
            $with = count($values) === 1 ? '(' . $values[0] . ')' : '(isCompanyUser in __set_more_than_once__)';
            $cond = (string) preg_replace('/(?<![.\w])' . preg_quote($var, '/') . '\b(?!\s*\()/', $with, $cond);
        }

        return $cond;
    };
    $findings = [];
    $stack = [];
    $vars = [];
    $derived = [];
    $inMacro = false;
    // A condition on the widget itself or a value read from it may be its own access check: check by hand.
    $widgetCond = static function (string $cond, string $kind) use (&$vars, &$derived): string {
        $names = array_keys($vars + $derived);
        if ($kind !== 'none' || $names === []) {
            return $kind;
        }

        return preg_match('/\b(?:' . implode('|', array_map('preg_quote', $names)) . ')\b/', $cond) === 1 ? 'unknown' : 'none';
    };
    $state = static function () use (&$stack): string {
        $states = array_column($stack, 'state');

        return in_array('pos', $states, true) ? 'pos' : (in_array('unknown', $states, true) ? 'unknown' : 'none');
    };
    $hit = static function (string $token, int $at) use (&$findings, $state, $file, $twigText): void {
        $s = $state();
        if ($s === 'pos') {
            return;
        }
        $f = ['file' => $file, 'line' => substr_count($twigText, "\n", 0, $at) + 1, 'token' => $token];
        if ($s === 'unknown') {
            $f['note'] = 'guard shape not decided: check by hand';
        }
        $findings[] = $f;
    };
    foreach ($nodes as $node) {
        $t = $node['text'];
        if ($node['type'] === 'tag' && preg_match('/^(\w+)\b\s*(.*)$/s', $t, $m) === 1) {
            [$name, $arg] = [$m[1], $m[2]];
            if ($name === 'macro' || $name === 'endmacro') {
                $inMacro = $name === 'macro';
                continue;
            }
            if ($inMacro) {
                continue; // a macro body is checked where the macro is called
            }
            if ($name === 'if') {
                $arg = $resolve($arg);
                $k = $widgetCond($arg, validate_business_guard_kind($arg, $constant));
                $stack[] = ['type' => 'if', 'kinds' => [$k], 'state' => $k === 'pos' ? 'pos' : ($k === 'unknown' ? 'unknown' : 'none')];
                continue;
            }
            if ($name === 'for') {
                $stack[] = ['type' => 'for', 'kinds' => [], 'state' => 'none'];
                continue;
            }
            if ($name === 'elseif' || $name === 'else') {
                $top = array_pop($stack);
                if ($top === null) {
                    continue;
                }
                if ($top['type'] === 'for') {
                    $stack[] = $top; // the empty branch of a loop: the guard around the loop still holds
                    continue;
                }
                $priorNeg = in_array('neg', $top['kinds'], true);
                $priorUnknown = in_array('unknown', $top['kinds'], true);
                if ($name === 'elseif') {
                    $arg = $resolve($arg);
                    $k = $widgetCond($arg, validate_business_guard_kind($arg, $constant));
                    $top['kinds'][] = $k;
                    $top['state'] = $priorNeg || $k === 'pos' ? 'pos' : ($priorUnknown || $k === 'unknown' ? 'unknown' : 'none');
                } else {
                    $top['state'] = $priorNeg ? 'pos' : ($priorUnknown ? 'unknown' : 'none');
                }
                $stack[] = $top;
                continue;
            }
            if ($name === 'endif' || $name === 'endfor') {
                $want = substr($name, 3);
                while (($top = array_pop($stack)) !== null && $top['type'] !== $want) {
                }
                continue;
            }
            if ($name === 'set') {
                if (preg_match('/^(\w+)\s*=\s*findWidget\(\s*[\'"](\w+)[\'"]/', $arg, $mm) === 1) {
                    $vars[$mm[1]] = $mm[2];
                } elseif (preg_match('/^(\w+)\s*=\s*(.*)$/s', $arg, $mm) === 1 && $vars !== [] && preg_match('/\b(?:' . implode('|', array_map('preg_quote', array_keys($vars + $derived))) . ')\b/', $mm[2]) === 1) {
                    $derived[$mm[1]] = true; // a value read from a widget (`set hasAccess = w.hasCompanyAccess`)
                }
                continue; // a set is no render; a set block's body is read as nodes
            }
            if (($name === 'widget' || $name === 'widgetGlobal') && preg_match('/^(\w+)\b/', $arg, $mm) === 1 && isset($vars[$mm[1]])) {
                if (in_array($vars[$mm[1]], $tokens, true)) {
                    $hit($vars[$mm[1]], $node['at']);
                }
                continue;
            }
        }
        if ($inMacro) {
            continue;
        }
        foreach ($macros as $mName => $mTokens) {
            if (preg_match('/(?<![\w])(?:\w+\.)?' . preg_quote($mName, '/') . '\s*\(/', $t) === 1) {
                foreach (array_unique($mTokens) as $token) {
                    $hit($token, $node['at']);
                }
            }
        }
        if ($node['type'] === 'print' && preg_match('/^(\w+)\b/', $t, $mm) === 1 && isset($vars[$mm[1]]) && in_array($vars[$mm[1]], $tokens, true)) {
            $hit($vars[$mm[1]], $node['at']);
            continue;
        }
        foreach ($tokensIn($t) as $token) {
            $hit($token, $node['at']);
        }
    }

    return $findings;
}

/** Is the plugin registered in PHP code (`new X(` or `X::class`), not only named in a comment or a string? */
function validate_php_registers(string $php, string $class): bool
{
    $code = '';
    foreach (token_get_all($php) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_INLINE_HTML], true)) {
            continue;
        }
        $code .= is_array($t) ? $t[1] : $t;
    }
    $name = '(?:\\\\?(?:[A-Za-z_]\w*\\\\)*)' . preg_quote($class, '/');

    return preg_match('/\bnew\s+' . $name . '\s*\(|\b' . $name . '::class\b/', $code) === 1;
}

/**
 * inventory --classify — every inventory source has a class line in the evidence file, and no
 * source classified `demo-leftover` is still in the manifest.
 *
 * @param list<array<string,mixed>> $inventory rows of validate_inventory
 * @return list<array<string,string>>
 */
function validate_inventory_classes(array $inventory, string $evidence): array
{
    $findings = [];
    $lines = explode("\n", $evidence);
    $classWord = '(project|generic-plumbing|demo-leftover)(?![\w-])';
    foreach ($inventory as $row) {
        $source = (string) $row['source'];
        $class = null;
        foreach ($lines as $line) {
            $at = strpos($line, $source);
            if ($at === false || preg_match('~^[\w./-]~', substr($line, $at + strlen($source), 1)) === 1 || ($at > 0 && preg_match('~[\w.-]$~', substr($line, 0, $at)) === 1 && !str_ends_with(substr($line, 0, $at), './'))) {
                continue;
            }
            $rest = substr($line, $at + strlen($source));
            if (str_contains($line, '|')) {
                // A table row: the class is the first cell after the path cell, and it starts with the class word.
                $cells = array_map('trim', explode('|', $rest));
                array_shift($cells);
                $cell = trim((string) (array_values(array_filter($cells, static fn (string $c): bool => $c !== ''))[0] ?? ''), " `*");
                if (!str_contains($cell, '?') && preg_match('/^' . $classWord . '/', $cell, $m) === 1) {
                    $class = $m[1];
                }
                continue;
            }
            // A list line: the path, a separator, then the class word.
            if (!str_contains($rest, '?') && preg_match('/^[`*]*\s*(?:[:=—–-]+|->)?\s*[`*]*' . $classWord . '/u', $rest, $m) === 1) {
                $class = $m[1];
            }
        }
        if ($class === null) {
            $findings[] = ['source' => $source, 'problem' => 'no class (project|generic-plumbing|demo-leftover) in the evidence file'];
        } elseif ($class === 'demo-leftover') {
            $findings[] = ['source' => $source, 'problem' => 'classified demo-leftover but still in the manifest'];
        }
    }

    return $findings;
}

/**
 * Glossary half of translation-coverage: `glossary.<from>` against `glossary.<to>` by key; a target
 * value identical to the source (three letters or more, not a path, not on the preserve list) is untranslated.
 *
 * @param list<string> $files
 * @param list<string> $preserve
 * @return array{findings: list<array<string,mixed>>, compared: int}
 */
function validate_glossary_diff(array $files, string $from, string $to, array $preserve = []): array
{
    $src = validate_glossary_map($files, $from);
    $dst = validate_glossary_map($files, $to);
    if ($src === null || $dst === null || $src === []) {
        return ['findings' => [], 'compared' => 0];
    }
    $keep = array_fill_keys($preserve, true);
    $identical = 0;
    $compared = 0;
    $sample = [];
    $missing = [];
    foreach ($src as $key => $sv) {
        $sv = trim($sv);
        $tv = trim($dst[$key] ?? '');
        if ($sv === '') {
            continue;
        }
        if ($tv === '') {
            $missing[] = $key;
            continue;
        }
        $compared++;
        $text = validate_translatable_text($sv);
        if ($tv !== $sv || validate_is_path_value($sv) || preg_match_all('/\p{L}/u', $text) < 3 || isset($keep[$key]) || isset($keep[$sv])) {
            continue;
        }
        $identical++;
        if (count($sample) < 3) {
            $sample[] = $key;
        }
    }
    $findings = [];
    if ($identical > 0) {
        $findings[] = ['file' => 'glossary', 'base' => 'translation', 'identical' => $identical, 'compared' => $compared, 'sample' => $sample];
    }
    if ($missing !== []) {
        $findings[] = ['file' => 'glossary', 'base' => 'translation', 'missing' => count($missing), 'compared' => $compared, 'sample' => array_slice($missing, 0, 3), 'problem' => "keys of glossary.{$from} with no or an empty glossary.{$to} value"];
    }

    return ['findings' => $findings, 'compared' => 1];
}

#!/usr/bin/env php
<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

/**
 * Compares the size allowances in bin/lint-plugins-limits.txt with the same file of a base commit.
 * An entry grows when its size is larger than in the base commit, or when the base commit has no such
 * entry. A smaller size or a removed entry passes. When the base commit has no limits file, the script
 * passes.
 *
 * To allow a growth, the pull request adds a line "path|limit|size|reason" to
 * bin/lint-plugins-limits.allow-growth. The size is the new size of the entry. Only the lines that the
 * base commit does not have count.
 *
 * Usage:
 *   php bin/lint-plugins-limits-growth.php --base=<git ref> [--root=<dir>]
 *
 * Exit codes: 0 no growth, or each growth has an allow line; 1 a growth has no allow line, or a new allow
 * line is not valid; 2 a wrong argument or an unknown ref.
 */

declare(strict_types=1);

const LIMITS_FILE = 'bin/lint-plugins-limits.txt';
const ALLOW_FILE = 'bin/lint-plugins-limits.allow-growth';

function stop(string $message): void
{
    fwrite(STDERR, $message . "\n");

    exit(2);
}

/**
 * @return array{0: int, 1: string} exit code and standard output
 */
function git(string $root, array $arguments): array
{
    $process = proc_open(array_merge(['git', '-C', $root], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

/**
 * The contents of $path in commit $ref, or null when the commit has no such file.
 */
function baseFile(string $root, string $ref, string $path): ?string
{
    [$exit] = git($root, ['cat-file', '-e', $ref . ':' . $path]);

    if ($exit !== 0) {
        return null;
    }

    return git($root, ['show', $ref . ':' . $path])[1];
}

function headFile(string $root, string $path): string
{
    return is_file($root . '/' . $path) ? (string)file_get_contents($root . '/' . $path) : '';
}

/**
 * The lines that are not empty and not a comment.
 *
 * @return list<string>
 */
function contentLines(string $contents): array
{
    $lines = [];

    foreach (preg_split('/\r\n|\r|\n/', $contents) as $line) {
        $line = trim($line);

        if ($line !== '' && !str_starts_with($line, '#')) {
            $lines[] = $line;
        }
    }

    return $lines;
}

/**
 * Entries "path|limit|size" as "path|limit" => size. A later line replaces an earlier one, as in
 * bin/lint-plugins.php. bin/lint-plugins.php reports lines that are not valid.
 *
 * @return array<string, int>
 */
function entries(string $contents): array
{
    $entries = [];

    foreach (contentLines($contents) as $line) {
        $fields = array_map('trim', explode('|', $line, 3));

        if (count($fields) === 3 && ctype_digit($fields[2])) {
            $entries[$fields[0] . '|' . $fields[1]] = (int)$fields[2];
        }
    }

    return $entries;
}

$baseRef = null;
$root = dirname(__DIR__);

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--base=')) {
        $baseRef = substr($argument, strlen('--base='));
    } elseif (str_starts_with($argument, '--root=')) {
        $root = substr($argument, strlen('--root='));

        if ($root === '' || !is_dir($root)) {
            stop(sprintf('--root= needs an existing directory; "%s" is not one.', $root));
        }
    } else {
        stop(sprintf('Unknown argument "%s". Usage: php bin/lint-plugins-limits-growth.php --base=<git ref> [--root=<dir>]', $argument));
    }
}

if ($baseRef === null || $baseRef === '') {
    stop('--base=<git ref> is required: the commit of the base branch to compare with.');
}

if (git($root, ['rev-parse', '--verify', '--quiet', $baseRef . '^{commit}'])[0] !== 0) {
    stop(sprintf('"%s" is not a commit in %s. Fetch the base branch first.', $baseRef, $root));
}

$baseLimits = baseFile($root, $baseRef, LIMITS_FILE);

if ($baseLimits === null) {
    echo sprintf("Size allowances: the base branch has no %s; nothing to compare.\n", LIMITS_FILE);

    exit(0);
}

$errors = [];
$allowed = [];
$baseAllowLines = contentLines(baseFile($root, $baseRef, ALLOW_FILE) ?? '');

foreach (array_diff(contentLines(headFile($root, ALLOW_FILE)), $baseAllowLines) as $line) {
    $fields = array_map('trim', explode('|', $line, 4));

    if (count($fields) !== 4 || !ctype_digit($fields[2]) || $fields[3] === '') {
        $errors[] = sprintf('%s: the line "%s" is not "path|limit|size|reason".', ALLOW_FILE, $line);

        continue;
    }

    $allowed[$fields[0] . '|' . $fields[1]] = (int)$fields[2];
}

$before = entries($baseLimits);
$allowedGrowth = [];

foreach (entries(headFile($root, LIMITS_FILE)) as $key => $size) {
    $old = $before[$key] ?? null;

    if ($old !== null && $size <= $old) {
        continue;
    }

    if (($allowed[$key] ?? null) === $size) {
        $allowedGrowth[] = sprintf('%s|%d', $key, $size);

        continue;
    }

    $errors[] = sprintf(
        '%s: "%s" %s. Make the file smaller, or add "%s|%d|<reason>" to %s in this pull request.',
        LIMITS_FILE,
        $key,
        $old === null ? sprintf('is a new entry of %d', $size) : sprintf('grew from %d to %d', $old, $size),
        $key,
        $size,
        ALLOW_FILE,
    );
}

foreach ($allowedGrowth as $entry) {
    echo sprintf("Size allowances: allowed: %s (%s)\n", $entry, ALLOW_FILE);
}

if ($errors !== []) {
    echo sprintf("Errors (%d):\n", count($errors));

    foreach ($errors as $message) {
        echo '  ' . $message . "\n";
    }

    exit(1);
}

echo sprintf("Size allowances: no entry grew against %s.\n", $baseRef);

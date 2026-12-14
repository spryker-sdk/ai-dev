<?php

/**
 * Reads the verdict lines of the spryker-verifier report.
 *
 * Usage (from the project root):
 *   php verdict.php [<report>] [--expect <N>]
 *
 * <report> defaults to .ai-dev/verifier-report.md. A verdict line starts at the line start:
 *   VERDICT <ac>: PASS|FAIL|BLOCKED [<one-line reason>]
 * <ac> has letters, digits, `.`, `_` and `-` only. A line that reads as a verdict line in another form
 * (indented, in Markdown such as `**VERDICT 2: FAIL**` or `- VERDICT 2: FAIL`, `Verdict 2: FAIL`, or
 * `VERDICT <id>` at the line start that does not parse) is an unreadable verdict line.
 * `1`, `AC1` and `01` are one AC, and the last line of an AC counts. --expect <N>: the ACs are numbered 1..N (`AC1` and `01` also mean
 * AC 1), and each of 1..N must have a verdict; any other id is listed as unexpected. Without --expect a missing AC is not
 * detected. Values that look like a password or a token in a reason are printed as *** (rl_clean() of run-log.php).
 *
 * Exit codes: 0 every AC is PASS (and, with --expect, each of 1..N has a verdict and no other id
 * exists); 1 an AC is FAIL or BLOCKED, an AC of 1..N has no verdict, an unexpected id, an unreadable
 * verdict line, or no verdict line exists; 2 the report cannot be read, or usage.
 */

declare(strict_types=1);

require_once __DIR__ . '/run-log.php';

/**
 * @return array<string, array{0: string, 1: string}> AC => [verdict, reason]
 */
function vd_parse(string $text): array
{
    $verdicts = [];
    if (preg_match_all('/^VERDICT[ \t]+([A-Za-z0-9._-]+):[ \t]*(PASS|FAIL|BLOCKED)\b[ \t]*(.*)$/m', $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $row) {
            $verdicts[$row[1]] = [$row[2], trim($row[3])];
        }
    }

    return $verdicts;
}

/**
 * The id of a line that reads as a verdict line but does not parse, or null: `VERDICT <id>` at the line
 * start, or `verdict <id>: pass|fail|blocked` in any case after indent and Markdown decoration
 * (`**`, `- `, `> `, `#`, a table pipe).
 */
function vd_unreadable(string $line): ?string
{
    if (vd_parse($line) !== []) {
        return null;
    }
    if (preg_match('/^VERDICT[ \t]+([^\s:]+)/', $line, $m)) {
        return $m[1];
    }
    $bare = (string) preg_replace('/^(?:[\s>*_`#|+-]+|\d+[.)][ \t]+)+/', '', $line);
    if (preg_match('/^verdict[ \t]+([^\s:*_`]+)[*_`]*[ \t]*:[ \t]*[*_`]*(?:pass|fail|blocked)\b/i', $bare, $m)) {
        return $m[1];
    }

    return null;
}

/**
 * The --expect check: each AC of 1..N has a verdict, and no other id exists.
 *
 * @param list<string> $ids the verdict ids as written
 *
 * @return list<string>
 */
function vd_expect_problems(array $ids, int $expect): array
{
    $wanted = $expect > 0 ? array_map('strval', range(1, $expect)) : [];
    $missing = array_diff($wanted, array_map('vd_ac_number', $ids));
    $unexpected = array_filter($ids, static fn (string $id): bool => !in_array(vd_ac_number($id), $wanted, true));
    $problems = [];
    if ($missing !== []) {
        $problems[] = 'no verdict for AC ' . implode(', ', $missing) . " (expected AC 1..{$expect})";
    }
    if ($unexpected !== []) {
        $problems[] = 'unexpected AC id(s) ' . implode(', ', $unexpected) . " (expected AC 1..{$expect})";
    }

    return $problems;
}

/** The AC number an id means: `AC1`, `AC-1`, `ac_01` and `01` are AC 1; another id stays as written. */
function vd_ac_number(string $id): string
{
    return preg_match('/^(?:ac[-_ ]?)?0*(\d+)$/i', $id, $m) ? $m[1] : $id;
}

function vd_mask(string $text): string
{
    return rl_clean($text)[0];
}

/**
 * @return array{0: int, 1: string} exit code, summary
 */
function vd_check(string $file, ?int $expect): array
{
    if (!is_file($file)) {
        return [2, "Verifier report not found: {$file}\n"];
    }
    // One AC per normalised id (`1`, `AC1`, `01`); the last line of an AC counts.
    $verdicts = [];
    $unreadable = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) file_get_contents($file)) ?: [] as $line) {
        foreach (vd_parse($line) as $raw => [$verdict, $reason]) {
            $id = vd_ac_number((string) $raw);
            unset($verdicts[$id]);
            $verdicts[$id] = [$verdict, $reason];
        }
        $id = vd_unreadable($line);
        if ($id !== null) {
            $unreadable[] = $id;
        }
    }
    $red = array_filter($verdicts, static fn (array $v): bool => $v[0] !== 'PASS');
    $out = 'Verdicts: ' . count($verdicts) . ' AC(s), ' . (count($verdicts) - count($red)) . " PASS\n";
    foreach (array_slice($red, 0, 8, true) as $ac => [$verdict, $reason]) {
        $out .= "  AC {$ac}: {$verdict}" . ($reason !== '' ? ' — ' . vd_mask($reason) : '') . "\n";
    }
    $problem = $red !== [];
    if ($unreadable !== []) {
        $out .= '  unreadable verdict line(s) for ' . vd_mask(implode(', ', array_unique($unreadable))) . " (the form is `VERDICT <ac>: PASS|FAIL|BLOCKED <reason>` at the line start, no Markdown)\n";
        $problem = true;
    }
    if ($verdicts === []) {
        $out .= "  no `VERDICT <ac>: PASS|FAIL|BLOCKED` line in the report\n";
        $problem = true;
    }
    if ($expect !== null) {
        foreach (vd_expect_problems(array_map('strval', array_keys($verdicts)), $expect) as $line) {
            $out .= "  {$line}\n";
            $problem = true;
        }
    }

    return [$problem ? 1 : 0, $out];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $args = array_slice($argv, 1);
    if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
        echo "Usage (from the project root): php verdict.php [<report>] [--expect <N>]\n";
        exit(0);
    }
    $expect = null;
    $file = '.ai-dev/verifier-report.md';
    for ($i = 0; $i < count($args); $i++) {
        if ($args[$i] === '--expect' && isset($args[$i + 1]) && ctype_digit($args[$i + 1])) {
            $expect = (int) $args[++$i];
        } elseif ($args[$i] !== '' && $args[$i][0] !== '-') {
            $file = $args[$i];
        } else {
            fwrite(STDERR, "Usage: php verdict.php [<report>] [--expect <N>]\n");
            exit(2);
        }
    }
    [$code, $out] = vd_check($file, $expect);
    echo $out;
    exit($code);
}

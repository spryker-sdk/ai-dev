<?php

/**
 * Reads the verdict lines of the spryker-verifier report.
 *
 * Usage (from the project root):
 *   php verdict.php [<report>] [--expect <N>]
 *
 * <report> defaults to .ai-dev/verifier-report.md. A verdict line starts at the line start:
 *   VERDICT <ac>: PASS|FAIL|BLOCKED [<one-line reason>]
 * `1`, `AC1` and `01` are one AC, and the last line of an AC counts. --expect <N>: the ACs are numbered 1..N (`AC1` and `01` also mean
 * AC 1), and each of 1..N must have a verdict; any other id is listed as unexpected. Without --expect a missing AC is not
 * detected. Values that look like a password or a token in a reason are printed as ***.
 *
 * Exit codes: 0 every AC is PASS (and, with --expect, each of 1..N has a verdict and no other id
 * exists); 1 an AC is FAIL or BLOCKED, an AC of 1..N has no verdict, an unexpected id, or no verdict
 * line exists; 2 the report cannot be read, or usage.
 */

declare(strict_types=1);

/**
 * @return array<string, array{0: string, 1: string}> AC => [verdict, reason]
 */
function vd_parse(string $text): array
{
    $verdicts = [];
    if (preg_match_all('/^VERDICT\s+(\S+?):\s*(PASS|FAIL|BLOCKED)\b[ \t]*(.*)$/m', $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $row) {
            $verdicts[$row[1]] = [$row[2], trim($row[3])];
        }
    }

    return $verdicts;
}

/** The AC number an id means: `AC1`, `AC-1`, `ac_01` and `01` are AC 1; another id stays as written. */
function vd_ac_number(string $id): string
{
    return preg_match('/^(?:ac[-_ ]?)?0*(\d+)$/i', $id, $m) ? $m[1] : $id;
}

function vd_mask(string $text): string
{
    $text = (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/\s@]+@#i', '$1***@', $text);
    $text = (string) preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 ***', $text);

    return (string) preg_replace('/(?<![A-Za-z0-9])([A-Za-z0-9_-]*(?:password|passwd|pwd|token|secret|api[_-]?key|cookie|authorization))(\s*[=:]\s*)(?!\*\*\*)("[^"]*"|\'[^\']*\'|[^\s"\',;&]+)/i', '$1$2***', $text);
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
    if (preg_match_all('/^VERDICT\s+(\S+?):\s*(PASS|FAIL|BLOCKED)\b[ \t]*(.*)$/m', (string) file_get_contents($file), $m, PREG_SET_ORDER)) {
        foreach ($m as $row) {
            $id = vd_ac_number($row[1]);
            unset($verdicts[$id]);
            $verdicts[$id] = [$row[2], trim($row[3])];
        }
    }
    $red = array_filter($verdicts, static fn (array $v): bool => $v[0] !== 'PASS');
    $out = 'Verdicts: ' . count($verdicts) . ' AC(s), ' . (count($verdicts) - count($red)) . " PASS\n";
    foreach (array_slice($red, 0, 8, true) as $ac => [$verdict, $reason]) {
        $out .= "  AC {$ac}: {$verdict}" . ($reason !== '' ? ' — ' . vd_mask($reason) : '') . "\n";
    }
    $problem = $red !== [];
    if ($verdicts === []) {
        $out .= "  no `VERDICT <ac>: PASS|FAIL|BLOCKED` line in the report\n";
        $problem = true;
    }
    if ($expect !== null) {
        $wanted = $expect > 0 ? array_map('strval', range(1, $expect)) : [];
        $ids = array_map(static fn ($id): string => vd_ac_number((string) $id), array_keys($verdicts));
        $missing = array_diff($wanted, $ids);
        $unexpected = array_diff(array_map('strval', array_keys($verdicts)), array_keys(array_filter(
            array_combine(array_map('strval', array_keys($verdicts)), $ids),
            static fn (string $n): bool => in_array($n, $wanted, true)
        )));
        if ($missing !== []) {
            $out .= '  no verdict for AC ' . implode(', ', $missing) . " (expected AC 1..{$expect})\n";
            $problem = true;
        }
        if ($unexpected !== []) {
            $out .= '  unexpected AC id(s) ' . implode(', ', $unexpected) . " (expected AC 1..{$expect})\n";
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

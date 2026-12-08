<?php

/**
 * Reads the verdict lines of the spryker-verifier report.
 *
 * Usage (from the project root):
 *   php verdict.php [<report>] [--expect <N>]
 *
 * <report> defaults to .ai-dev/verifier-report.md. A verdict line starts at the line start:
 *   VERDICT <ac>: PASS|FAIL|BLOCKED [<one-line reason>]
 * The last line of an AC counts. --expect <N> is the number of ACs that must have a verdict.
 *
 * Exit codes: 0 every AC is PASS (and, with --expect, N ACs have a verdict); 1 an AC is FAIL or
 * BLOCKED, an AC has no verdict, or no verdict line exists; 2 the report cannot be read, or usage.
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

/**
 * @return array{0: int, 1: string} exit code, summary
 */
function vd_check(string $file, ?int $expect): array
{
    if (!is_file($file)) {
        return [2, "Verifier report not found: {$file}\n"];
    }
    $verdicts = vd_parse((string) file_get_contents($file));
    $red = array_filter($verdicts, static fn (array $v): bool => $v[0] !== 'PASS');
    $out = 'Verdicts: ' . count($verdicts) . ' AC(s), ' . (count($verdicts) - count($red)) . " PASS\n";
    foreach (array_slice($red, 0, 8, true) as $ac => [$verdict, $reason]) {
        $out .= "  AC {$ac}: {$verdict}" . ($reason !== '' ? " — {$reason}" : '') . "\n";
    }
    $problem = $red !== [];
    if ($verdicts === []) {
        $out .= "  no `VERDICT <ac>: PASS|FAIL|BLOCKED` line in the report\n";
        $problem = true;
    }
    if ($expect !== null && count($verdicts) !== $expect) {
        $out .= "  expected {$expect} AC verdict(s), found " . count($verdicts) . "\n";
        $problem = true;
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
        } elseif ($args[$i][0] !== '-') {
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

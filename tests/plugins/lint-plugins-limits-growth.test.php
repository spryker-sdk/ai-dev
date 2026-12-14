<?php

declare(strict_types=1);

/** Zero-dependency test for bin/lint-plugins-limits-growth.php. Builds local git repositories only. */

const GROWTH_SCRIPT = __DIR__ . '/../../bin/lint-plugins-limits-growth.php';
const LIMITS = 'bin/lint-plugins-limits.txt';
const ALLOW = 'bin/lint-plugins-limits.allow-growth';
const HEADER = "# path|limit|size\n\n";

$failures = 0;
$count = 0;

function check(string $name, bool $ok, string $output = ''): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";

    if (!$ok) {
        $failures++;
        echo '         ' . str_replace("\n", "\n         ", trim($output)) . "\n";
    }
}

// The user and system git configuration must not change the test repositories.
putenv('GIT_CONFIG_GLOBAL=/dev/null');
putenv('GIT_CONFIG_NOSYSTEM=1');

$base = sys_get_temp_dir() . '/lint_plugins_growth_' . getmypid();
$caseNumber = 0;

/** @return array{0: int, 1: string} exit code and output */
function run(array $command, ?string $cwd = null): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

function put(string $root, array $files): void
{
    foreach ($files as $path => $contents) {
        if ($contents === null) {
            @unlink($root . '/' . $path);

            continue;
        }

        @mkdir(dirname($root . '/' . $path), 0777, true);
        file_put_contents($root . '/' . $path, $contents);
    }
}

/**
 * A git repository with one commit of $baseFiles, then $headFiles written into the working tree.
 * A null content deletes the file.
 */
function repo(array $baseFiles, array $headFiles = []): string
{
    global $base, $caseNumber;
    $root = sprintf('%s/case%d', $base, ++$caseNumber);
    @mkdir($root . '/bin', 0777, true);
    put($root, $baseFiles);

    $git = ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false'];
    run(['git', 'init', '-q'], $root);
    run(['git', 'add', '-A'], $root);
    run(array_merge($git, ['commit', '-q', '--allow-empty', '-m', 'base']), $root);
    put($root, $headFiles);

    return $root;
}

/** @return array{0: int, 1: string} exit code and output */
function growth(string ...$options): array
{
    return run(array_merge([PHP_BINARY, GROWTH_SCRIPT], $options));
}

$skill = 'plugins/demo/skills/alpha/SKILL.md';
$baseLimits = [LIMITS => HEADER . "$skill|skill-size|31000\nplugins/demo|descriptions-total|8100\n"];

// --- no growth ----------------------------------------------------------------------
[$exit, $out] = growth('--root=' . repo($baseLimits), '--base=HEAD');
check('an unchanged file passes', $exit === 0, $out);

[$exit, $out] = growth('--root=' . repo($baseLimits, [LIMITS => "$skill|skill-size|30900\nplugins/demo|descriptions-total|8100\n"]), '--base=HEAD');
check('a smaller size and changed comments pass', $exit === 0, $out);

[$exit, $out] = growth('--root=' . repo($baseLimits, [LIMITS => HEADER . "$skill|skill-size|31000\n"]), '--base=HEAD');
check('a removed entry passes', $exit === 0, $out);

[$exit, $out] = growth('--root=' . repo([], [LIMITS => HEADER . "$skill|skill-size|31000\n"]), '--base=HEAD');
check('a base branch without the file passes with a message', $exit === 0 && str_contains($out, 'the base branch has no ' . LIMITS), $out);

// --- growth ---------------------------------------------------------------------------
$grown = [LIMITS => HEADER . "$skill|skill-size|31500\nplugins/demo|descriptions-total|8100\n"];

[$exit, $out] = growth('--root=' . repo($baseLimits, $grown), '--base=HEAD');
check(
    'a larger size fails and names the allow line',
    $exit === 1
        && str_contains($out, "\"$skill|skill-size\" grew from 31000 to 31500")
        && str_contains($out, sprintf('add "%s|skill-size|31500|<reason>" to %s', $skill, ALLOW)),
    $out,
);

$added = [LIMITS => HEADER . "$skill|skill-size|31000\nplugins/demo|descriptions-total|8100\nplugins/demo/agents/helper.agent.md|agent-body|30100\n"];

[$exit, $out] = growth('--root=' . repo($baseLimits, $added), '--base=HEAD');
check('a new entry fails', $exit === 1 && str_contains($out, '"plugins/demo/agents/helper.agent.md|agent-body" is a new entry of 30100'), $out);

[$exit, $out] = growth('--root=' . repo($baseLimits, [LIMITS => HEADER . "$skill|skill-size|31000\n$skill|skill-size|31600\n"]), '--base=HEAD');
check('a repeated entry counts with its last value, like the lint', $exit === 1 && str_contains($out, 'grew from 31000 to 31600'), $out);

// --- allow-growth marker ----------------------------------------------------------------
[$exit, $out] = growth('--root=' . repo($baseLimits, $grown + [ALLOW => "$skill|skill-size|31500|New upgrade step.\n"]), '--base=HEAD');
check('a growth with a new allow line passes and lists the allowed growth', $exit === 0 && str_contains($out, 'allowed: ' . $skill), $out);

[$exit, $out] = growth('--root=' . repo($baseLimits, $added + [ALLOW => "plugins/demo/agents/helper.agent.md|agent-body|30100|Needs the full table.\n"]), '--base=HEAD');
check('a new entry with a new allow line passes', $exit === 0, $out);

[$exit, $out] = growth('--root=' . repo($baseLimits, $grown + [ALLOW => "$skill|skill-size|31400|Smaller size.\n"]), '--base=HEAD');
check('an allow line with another size does not allow the growth', $exit === 1 && str_contains($out, 'grew from 31000 to 31500'), $out);

[$exit, $out] = growth('--root=' . repo($baseLimits + [ALLOW => "$skill|skill-size|31500|Old reason.\n"], $grown), '--base=HEAD');
check('an allow line that the base branch already has does not count', $exit === 1 && str_contains($out, 'grew from 31000 to 31500'), $out);

[$exit, $out] = growth('--root=' . repo($baseLimits, $grown + [ALLOW => "$skill|skill-size|31500|\n"]), '--base=HEAD');
check('an allow line without a reason fails', $exit === 1 && str_contains($out, 'is not "path|limit|size|reason"'), $out);

// --- usage ----------------------------------------------------------------------------------
$root = repo($baseLimits);

[$exit, $out] = growth('--root=' . $root);
check('a missing --base exits 2', $exit === 2 && str_contains($out, '--base=<git ref> is required'), $out);

[$exit, $out] = growth('--root=' . $root, '--base=no-such-ref');
check('an unknown ref exits 2', $exit === 2 && str_contains($out, '"no-such-ref" is not a commit'), $out);

[$exit, $out] = growth('--root=' . $base . '/missing', '--base=HEAD');
check('a missing --root directory exits 2', $exit === 2 && str_contains($out, '--root= needs an existing directory'), $out);

// --- clean up ----------------------------------------------------------------------
exec('rm -rf ' . escapeshellarg($base));

echo sprintf("\n%d checks, %d failed\n", $count, $failures);

exit($failures === 0 ? 0 : 1);

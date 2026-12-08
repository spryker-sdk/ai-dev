<?php

declare(strict_types=1);

const SCRIPT_DIR = __DIR__ . "/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts";

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return array{0: int, 1: string} */
function run_script(string $script, array $args, string $project): array
{
    $env = array_merge(getenv(), ["SPRYKER_PROJECT_ROOT" => $project]);
    $p = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . "/" . $script], $args), [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes, $project, $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return [proc_close($p), $out];
}

function put(string $file, string $content): void
{
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, $content);
}

function project(): string
{
    $dir = sys_get_temp_dir() . "/up-test-" . bin2hex(random_bytes(4));
    put($dir . "/composer.json", "{}");
    mkdir($dir . "/src/Pyz", 0775, true);

    return $dir;
}

$sections = ['Versions moved', 'Tooling and deploy', 'Damage found', 'Deprecations', 'Static checks', 'Tests', 'Tests already red', 'Back Office crawl and verifier', 'Publish check', 'Pending DB migrations', 'Features', 'Performance fixes', 'What is proven and what is not'];
$report = "Majors: 1\n";
foreach ($sections as $s) {
    $report .= "## $s\n";
}
$report .= "FooTest::testBar\nBack Office crawl: not run. Publish check: not run.\n";

$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($state . '/lock-diff-report.json', json_encode(['major' => [['package' => 'spryker/a']]]));
put($state . '/failing-tests-baseline.txt', "FooTest::testBar\n");
put($dir . '/rep.md', $report);
// all other evidence files exist except the two named in the report
foreach (['backoffice-smoke-report.json', 'storage-search-counts-report.json', 'codecept-final.txt', 'verifier-report.md', 'tool-runs-final.json', 'security-fixes.md'] as $f) {
    put($state . '/' . $f, '[]');
}
put($state . '/performance-fixes.json', '{"pages":{}}');

[$code] = run_script('check-upgrade-report.php', ['developer', $dir . '/rep.md'], $dir);
check('developer: complete report passes', $code === 0);
put($dir . '/bad.md', str_replace(['Majors: 1', 'FooTest::testBar', '## Features'], ['Majors: 2', 'x', '## Y'], $report));
[$code, $out] = run_script('check-upgrade-report.php', ['developer', $dir . '/bad.md'], $dir);
check('developer: wrong count, missing red test and section fail', $code === 1 && str_contains($out, 'Majors is 2') && str_contains($out, 'section missing: Features'));
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dir);
check('unproven: all evidence present, none listed', $code === 0);
unlink($state . '/backoffice-smoke-report.json');
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dir);
check('unproven: missing smoke report is listed', $code === 1 && str_contains($out, 'Back Office crawl'));

put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.0.0 | none | fixed |\n");
put($state . '/findings.md', "| orders | wrong total | src/Pyz/X.php:10 | Current behavior not covered by a test |\n");
put($dir . '/h.md', "SA-1 fixed. See src/Pyz/X.php:10\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
check('handover: all rows present passes', $code === 0);
put($dir . '/h2.md', "nothing\n");
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $dir . '/h2.md'], $dir);
check('handover: dropped security row and finding fail', $code === 1 && str_contains($out, 'SA-1'));

exit($failures === 0 ? 0 : 1);

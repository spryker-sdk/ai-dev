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

/** A state comparison result as dump-state.php --compare writes it, with two full dumps. */
function proof(string $state, array $parts = ['database' => true, 'keyValue' => true, 'search' => true], string $verdict = 'equal', array $differences = []): void
{
    foreach (['deployed', 'fresh'] as $label) {
        put($state . "/state-$label.json", json_encode(['label' => $label, 'tables' => ['t' => ['rows' => 1, 'hash' => 'x']], 'parts' => $parts]));
        touch($state . "/state-$label.json", time() - 60);
    }
    put($state . '/state-compare-report.json', json_encode(['createdAt' => date('c'), 'dumps' => [['file' => 'state-deployed.json'], ['file' => 'state-fresh.json']], 'verdict' => $verdict, 'differences' => $differences, 'notCompared' => []]));
}

function project(): string
{
    $dir = sys_get_temp_dir() . "/up-test-" . bin2hex(random_bytes(4));
    put($dir . "/composer.json", "{}");
    mkdir($dir . "/src/Pyz", 0775, true);

    return $dir;
}

$sections = ['Versions moved', 'Tooling and deploy', 'Damage found', 'Deprecations', 'Static checks', 'Tests', 'Tests already red', 'Back Office crawl and verifier', 'Publish check', 'Pending DB migrations', 'Features', 'Performance fixes', 'What is proven and what is not'];
$report = "";
foreach ($sections as $s) {
    $report .= "## $s\n";
    if ($s === 'Versions moved') {
        $report .= "Majors: 1\n";
    }
    if ($s === 'Tests already red') {
        $report .= "- FooTest::testBar\n";
    }
}
$report .= "- Proven in the container: the suites match the baseline.\n";

$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($state . '/lock-diff-report.json', json_encode(['major' => [['package' => 'spryker/a']]]));
put($state . '/failing-tests-baseline.txt', "FooTest::testBar\n");
put($dir . '/rep.md', $report);
// all other evidence files exist except the two named in the report
foreach (['backoffice-smoke-report.json', 'storage-search-counts-report.json', 'verifier-report.md', 'tool-runs-final.json', 'security-fixes.md'] as $f) {
    put($state . '/' . $f, '[]');
}
put($state . '/codecept-final.txt', "Tests: 2, Assertions: 2, Failures: 1.\nFAILURES!\nexit 1\n");
put($state . '/performance-fixes.json', '{"pages":{}}');
put($state . '/api-smoke-baseline.json', json_encode(['results' => []]));
touch($state . '/api-smoke-baseline.json', time() - 60);
put($state . '/api-smoke-report.json', json_encode(['results' => [], 'baseline' => 'api-smoke-baseline.json']));
proof($state);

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

// developer: the "What is proven" check
$dev = fn (string $name, string $text): array => (put($dir . '/' . $name, $text) ?? true) ? run_script('check-upgrade-report.php', ['developer', $dir . '/' . $name], $dir) : [];
// the not-run lines: the set of ids must equal the checks without evidence
@unlink($state . '/backoffice-smoke-report.json');
[$code, $out] = $dev('nolines.md', $report);
check('developer: a check without evidence and no not-run line fails', $code === 1 && str_contains($out, 'not-run: backoffice-crawl'));
[$code, $out] = $dev('ok-line.md', $report . "- not-run: backoffice-crawl — no browser in the container\n");
check('developer: the not-run line of the missing check passes as an open item (exit 3, listed)', $code === 3 && str_contains($out, 'Open items: 1') && str_contains($out, 'not run: backoffice-crawl'));
[$code, $out] = $dev('extra.md', $report . "- not-run: backoffice-crawl — no browser\n- not-run: publish-check — x\n");
check('developer: a not-run line for a check that ran fails', $code === 1 && str_contains($out, 'publish-check'));
[$code, $out] = $dev('unknown.md', $report . "- not-run: backoffice-crawl — x\n- not-run: crawl — x\n");
check('developer: an unknown id fails', $code === 1 && str_contains($out, 'unknown id'));
[$code] = $dev('outside.md', str_replace('## What is proven and what is not', "## Damage found extra\n- not-run: backoffice-crawl — x\n## What is proven and what is not", $report));
check('developer: a not-run line outside section 12 does not count', $code === 1);
foreach ([
    '- Not run: nothing — Back Office crawl, Publish check and the tests all ran green.',
    '- Not run: acceptance suites (the Back Office crawl replaced them).',
    "### Back Office crawl\nNot run in Phase 0 because of the login bug; ran in Phase 6.5: 214 pages green.",
    '- Back Office crawl: not run-time errors, all 214 pages green.',
    '- Back Office crawl - not proven wrong: every page answered 200.',
    '| Back Office crawl | not run |',
    '- not-run: backoffice-crawlx — typo',
] as $prose) {
    [$code] = $dev('prose.md', $report . $prose . "\n");
    check('developer: free text is no not-run line: ' . strtok($prose, "\n"), $code === 1);
}
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dir);
preg_match_all('/^- not-run: .*$/m', $out, $printed);
[$code] = $dev('pasted.md', $report . implode("\n", $printed[0]) . "\n");
check('unproven prints lines that pass when pasted (open items: exit 3)', count($printed[0]) === 1 && $code === 3);
put($state . '/backoffice-smoke-report.json', '[]');

// the Glue API compare: a report newer than an applicable baseline; a not-applicable baseline needs no line
touch($state . '/api-smoke-report.json', time() - 120);
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dir);
[$devCode, $devOut] = $dev('api-noline.md', $report);
[$lineCode, $lineOut] = $dev('api-line.md', $report . "- not-run: api-smoke — the Glue applications did not boot\n");
check('developer: an API report older than the applicable baseline is a not-run line (missing: problem; written: open item, exit 3)', $code === 1 && str_contains($out, '- not-run: api-smoke — ') && str_contains($out, 'api-smoke-report.json')
    && $devCode === 1 && str_contains($devOut, 'not-run: api-smoke') && $lineCode === 3 && str_contains($lineOut, 'not run: api-smoke'));
unlink($state . '/api-smoke-report.json');
unlink($state . '/api-smoke-baseline.json');
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dir);
put($state . '/api-smoke-baseline.json', json_encode(['notApplicable' => 'deploy.dev.yml names no Glue application']));
[$naCode, $naOut] = run_script('check-upgrade-report.php', ['unproven'], $dir);
check('unproven: no API baseline and no report -> not-run api-smoke; a not-applicable baseline -> no line', $code === 1 && str_contains($out, 'not-run: api-smoke') && $naCode === 0 && !str_contains($naOut, 'api-smoke'));
put($state . '/api-smoke-baseline.json', json_encode(['results' => []]));
touch($state . '/api-smoke-baseline.json', time() - 60);
put($state . '/api-smoke-report.json', json_encode(['results' => [], 'baseline' => 'api-smoke-baseline.json']));

// near misses
put($state . '/failing-tests-baseline.txt', "FooTest::testBar\n");
[$code] = $dev('nm2.md', str_replace('FooTest::testBar', 'FooTest::testBarBaz', $report));
check('developer: a longer test name is not the red test', $code === 1);
[$code] = $dev('nm1.md', str_replace("Majors: 1\n", '', $report) . "Majors: 1\n");
check('developer: Majors outside "Versions moved" fails', $code === 1);
rename($state . '/lock-diff-report.json', $state . '/lock-diff-report.json.off');
[$code, $out] = $dev('nolock.md', $report);
check('developer: no lock-diff-report.json is a problem', $code === 1 && str_contains($out, 'not checked'));
rename($state . '/lock-diff-report.json.off', $state . '/lock-diff-report.json');

// the skill's example report passes the check with the same state
$example = (string)file_get_contents(SCRIPT_DIR . '/../EXAMPLE-UPGRADE-REPORT.md');
put($state . '/failing-tests-baseline.txt', "PyzTest\\Zed\\<Module>\\Business\\<Name>FacadeTest::test<Behaviour>\n");
put($state . '/backoffice-smoke-report.json', '[]');
put($state . '/lock-diff-report.json', json_encode(['major' => array_fill(0, 170, ['package' => 'x'])]));
[$code, $out] = $dev('example.md', $example);
check('developer: EXAMPLE-UPGRADE-REPORT.md passes', $code === 0);
if ($code !== 0) { echo $out; }
put($state . '/failing-tests-baseline.txt', "FooTest::testBar\n");
put($state . '/lock-diff-report.json', json_encode(['major' => [['package' => 'spryker/a']]]));

// handover: header rows, release step status, finding status, whole tokens
put($state . '/security-fixes.md', "| Issue | Affected modules | Extra steps | Status |\n|---|---|---|---|\n| SA-1 | spryker/a: 1.0.0 | none | fixed |\n");
put($state . '/findings.md', "| Area | Finding | Where | Status |\n|---|---|---|---|\n| orders | wrong total | src/Pyz/X.php:10 | Current behavior not covered by a test |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
check('handover: table header rows are not data rows', $code === 0);
foreach (['To verify', 'not verified', '`to verify`'] as $status) {
    put($state . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | $status |\n");
    [$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
    check("handover: release step status '$status' fails", $code === 1);
}
put($state . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | `Verified` |\n| x | y | not needed |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
check('handover: verified and not needed pass', $code === 0);
put($state . '/performance-fixes.json', json_encode(['pages' => [['fixes' => [['id' => 'p-1', 'status' => 'Deferred']]]]]));
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
check('handover: a missing Deferred fix fails', $code === 1);
put($state . '/performance-fixes.json', '{"pages":{}}');
put($state . '/findings.md', "| orders | wrong total | src/Pyz/X.php:10 | TODO |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
check('handover: a finding status outside the list fails', $code === 1);
put($state . '/findings.md', "| unused code | old controller | src/Pyz/X.php:10 | route removed in 2023 |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h.md'], $dir);
check('handover: unused code takes a free reason', $code === 0);
put($state . '/findings.md', "| orders | wrong total | src/Pyz/X.php:10 | Current behavior not covered by a test |\n");
put($dir . '/h3.md', "SA-10 fixed. See src/Pyz/X.php:100\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $dir . '/h3.md'], $dir);
check('handover: SA-10 and X.php:100 do not match SA-1 and X.php:10', $code === 1);

// unproven: every check finds matrix rows
$empty = project();
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $empty);
check('unproven: every check names matrix rows', $code === 1 && !str_contains($out, 'rows: none'));
// a usage error writes nothing
$fresh = project();
[$code] = run_script('check-upgrade-report.php', ['developer', 'missing.md'], $fresh);
check('developer: missing report is exit 2 and writes nothing', $code === 2 && !is_dir($fresh . '/.spryker-upgrade'));
// the state override outside the project writes no .gitignore outside
$outside = sys_get_temp_dir() . '/up-outside-' . bin2hex(random_bytes(4));
$env = array_merge(getenv(), ['SPRYKER_PROJECT_ROOT' => $fresh, 'SPRYKER_UPGRADE_STATE_DIR' => $outside . '/state']);
$p = proc_open([PHP_BINARY, SCRIPT_DIR . '/check-upgrade-report.php', 'unproven'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $fresh, $env);
stream_get_contents($pipes[1]);
proc_close($p);
check('state override outside the project: no .gitignore outside', !is_file($outside . '/.gitignore'));

// --- recheck ---
put($state . '/failing-tests-baseline.txt', "FooTest::testBar\n");
put($state . '/lock-diff-report.json', json_encode(['major' => [['package' => 'spryker/a']]]));
[$code] = $dev('bold.md', str_replace("Majors: 1\n", "**Majors:** 1\n", $report));
check('developer: **Majors:** 1 is read', $code === 0);
[$code] = $dev('db.md', str_replace('## Pending DB migrations', '## 9. Pending database migrations', $report));
check('developer: "Pending database migrations" is the section', $code === 0);

// handover: HTML cells, endpoints in URLs, and the skill's own example report
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.0.0 | none | fixed |\n");
put($state . '/findings.md', "| orders | wrong total | src/Pyz/X.php:10 | Current behavior not covered by a test |\n| back office | slow | Back Office > Sales > Orders | Current behavior not covered by a test |\n| checkout | 500 | /checkout/summary | Current behavior not covered by a test |\n");
put($state . '/release-steps.md', '');
put($dir . '/h6.html', "<table><tr><td>SA-1</td><td>src/Pyz/X.php:10</td></tr></table><p>Back Office &gt; Sales &gt; Orders</p><p>The endpoint https://shop.local/checkout/summary fails.</p>");
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $dir . '/h6.html'], $dir);
check('handover: HTML with adjacent cells, entities and an endpoint in a URL passes', $code === 0);
$example = (string)file_get_contents(SCRIPT_DIR . '/../EXAMPLE-HANDOVER-REPORT.md');
put($state . '/security-fixes.md', "| Issue | Affected modules | Extra steps | Status |\n|---|---|---|---|\n"
    . "| A guest could open the return slip of another customer's order | spryker-shop/sales-return-page: 2.4.0 | none | fixed |\n"
    . "| The quote request page showed the prices of another company's quote | spryker-shop/quote-request-page: 3.1.0 | none | not fixed: project override src/Pyz/Yves/QuoteRequestPage/Controller/QuoteRequestViewController.php |\n");
put($state . '/findings.md', "| carts | volume prices | Cart | Current behavior covered by a test |\n| orders | HTTP 500 | Storefront order details | Fixed in the tests pull request |\n| back office | company name | Back Office customers list | Current behavior not covered by a test |\n");
put($state . '/release-steps.md', "| vendor/bin/console publish:trigger-events -r product_attachment | storage table | verified |\n");
put($dir . '/example-handover.md', $example);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $dir . '/example-handover.md'], $dir);
check('handover: EXAMPLE-HANDOVER-REPORT.md passes (Markdown)', $code === 0);
put($dir . '/lt-gt.md', "Fixed in `x` < 3.1.0.\n\n| Release | -> |\n\n" . $example);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $dir . '/lt-gt.md'], $dir);
check('handover: a "<" in Markdown text and a later "->" do not hide the text between them', $code === 0 && !str_contains($out, 'not in the report'));
$html = '<html><body>' . preg_replace_callback('/^\|(.*)\|$/m', static fn (array $m): string => '<tr><td>' . implode('</td><td>', array_map('htmlspecialchars', explode('|', $m[1]))) . '</td></tr>', htmlspecialchars_decode($example)) . '</body></html>';
put($dir . '/example-handover.html', $html);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $dir . '/example-handover.html'], $dir);
check('handover: EXAMPLE-HANDOVER-REPORT.md passes (as HTML cells)', $code === 0);
put($dir . '/example-typo.html', str_replace(["'", '&#039;'], '&rsquo;', $html)); check('typo fixture holds &rsquo;', substr_count((string) file_get_contents($dir . '/example-typo.html'), '&rsquo;') >= 2);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $dir . '/example-typo.html'], $dir);
check('handover: typographic apostrophes compare as plain ones', $code === 0);

// --- a verified release step needs the state comparison result ---
$rp = project();
$rs = $rp . '/.spryker-upgrade/state';
put($rs . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | verified |\n");
put($rp . '/h.md', "nothing to name\n");
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: no comparison result is a finding that names the commands', $code === 1 && str_contains($out, 'no state comparison result') && str_contains($out, 'dump-state.php --dump deployed'));
put($rs . '/storage-search-counts-report.json', json_encode(['verdict' => 'ok', 'tables' => []]));
[$code] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a row-count report is no proof', $code === 1);
proof($rs);
[$code] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a current, equal comparison of all parts passes', $code === 0);
touch($rs . '/state-fresh.json', time() + 60);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a result older than a dump fails', $code === 1 && str_contains($out, 'older than the dump'));
proof($rs, ['database' => true, 'keyValue' => false, 'search' => true]);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a dump without the key-value part fails', $code === 1 && str_contains($out, 'key-value storage is not in the dump'));
proof($rs, ['database' => true, 'keyValue' => true]);
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a dump without the search part fails', $code === 1 && str_contains($out, 'search engine is not in the dump'));
proof($rs, ['database' => true, 'keyValue' => true, 'search' => true], 'different', ['table spy_x_storage: 2 rows vs 1 rows']);
[$code] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a difference not named in release-steps.md fails', $code === 1);
put($rs . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | verified |\n| vendor/bin/console publish:trigger-events -r x | fills spy_x_storage | verified |\n");
touch($rs . '/state-compare-report.json');
[$code] = run_script('check-upgrade-report.php', ['handover', $rp . '/h.md'], $rp);
check('verified: a difference named in release-steps.md passes', $code === 0);
unlink($rs . '/state-compare-report.json');
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $rp);
check('unproven: no comparison result lists the release-step proof', str_contains($out, 'not-run: release-step-proof'));

// --- open items: release steps that the run could not prove ---
$op = project();
$os = $op . '/.spryker-upgrade/state';
put($op . '/h.md', "Release steps not verified: vendor/bin/console queue:setup (needs production data).\n");
put($os . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | to verify: needs production data |\n");
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $op . '/h.md'], $op);
check('handover: "to verify: <reason>" named in the report -> exit 3, listed as an open item', $code === 3 && str_contains($out, 'Open items: 1') && str_contains($out, 'release step to verify: vendor/bin/console queue:setup — needs production data'));
put($os . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | not proven: needs a third reset |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $op . '/h.md'], $op);
check('handover: "not proven: <reason>" -> exit 3', $code === 3);
put($op . '/h-none.md', "nothing\n");
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $op . '/h-none.md'], $op);
check('handover: an open release step missing in the report -> exit 1', $code === 1 && str_contains($out, 'not in the report'));
put($os . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | to verify: |\n");
[$code, $out] = run_script('check-upgrade-report.php', ['handover', $op . '/h.md'], $op);
check('handover: an open release step without a reason -> exit 1', $code === 1 && str_contains($out, 'without a reason'));
proof($os);
put($os . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | verified (state comparison equal) |\n| x | y | not needed — the data has no such rows |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $op . '/h-none.md'], $op);
check('handover: a note after "verified" or "not needed" passes', $code === 0);
put($os . '/release-steps.md', "| vendor/bin/console queue:setup | new queue | verifiedx |\n");
[$code] = run_script('check-upgrade-report.php', ['handover', $op . '/h-none.md'], $op);
check('handover: a state word that only starts like "verified" fails', $code === 1);
[$code, $out] = run_script('check-upgrade-report.php', ['--help'], $op);
check('--help names the exit codes, exit 0', $code === 0 && str_contains($out, '3 no problem, open items'));

// --- developer: aborted final run, suites without signal, PHPStan above the Phase 0 baseline ---
$dp = project();
$ds = $dp . '/.spryker-upgrade/state';
put($ds . '/lock-diff-report.json', json_encode(['major' => [['package' => 'spryker/a']]]));
put($ds . '/failing-tests-baseline.txt', "FooTest::testBar\n");
foreach (['backoffice-smoke-report.json', 'storage-search-counts-report.json', 'verifier-report.md', 'tool-runs-final.json', 'security-fixes.md'] as $f) {
    put($ds . '/' . $f, '[]');
}
put($ds . '/performance-fixes.json', '{"pages":{}}');
put($ds . '/api-smoke-baseline.json', json_encode(['notApplicable' => 'deploy.dev.yml names no Glue application']));
proof($ds);
$devIn = fn (string $name, string $text): array => (put($dp . '/' . $name, $text) ?? true) ? run_script('check-upgrade-report.php', ['developer', $dp . '/' . $name], $dp) : [];
put($ds . '/codecept-final.txt', "Business Tests (40) ----\n✔ FooTest: A (0.01s)\nFATAL ERROR. TESTS NOT FINISHED.\nAllowed memory size of 1073741824 bytes exhausted (tried to allocate 294912 bytes)\nexit 255\n");
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dp);
check('unproven: a final test run that aborted at the memory limit is no evidence', $code === 1 && str_contains($out, 'not-run: final-tests') && str_contains($out, 'memory limit of 1024M exhausted'));
[$code, $out] = $devIn('aborted.md', $report);
check('developer: an aborted final run without its not-run line -> exit 1', $code === 1 && str_contains($out, 'not-run: final-tests'));
put($ds . '/codecept-final.txt', "OK (1 test, 1 assertion)\nexit 0\n");
$suiteRun = static fn (int $red, int $green): string => "Codeception PHP Testing Framework v5.1.2\n[PyzTest\\Zed\\Foo]: tests from /data/tests\n\nBusiness Tests ($red) ----\n"
    . str_repeat("✖ FooTest: Red (0.01s)\n", $red) . str_repeat("✔ FooTest: Green (0.01s)\n", $green)
    . "----\nTime: 00:01.000, Memory: 40.00 MB\n\nFAILURES!\nTests: " . ($red + $green) . ", Assertions: 1, Failures: $red.\nexit 0\n";
put($ds . '/codecept-baseline.txt', $suiteRun(1, 9));
[$code] = $devIn('signal.md', $report);
check('developer: a suite with 10 % red tests gives a signal, no line needed', $code === 0);
put($ds . '/codecept-baseline.txt', $suiteRun(3, 7));
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dp);
check('unproven: a suite with more than 10 % red tests -> a not-proven line', $code === 1 && str_contains($out, '- not-proven: PyzTest\\Zed\\Foo Business — 3 of 10 tests red in codecept-baseline.txt'));
[$code, $out] = $devIn('nosignal.md', $report);
check('developer: a suite without signal and no not-proven line -> exit 1', $code === 1 && str_contains($out, 'not-proven line missing'));
$notProven = "- not-proven: `PyzTest\\Zed\\Foo Business` — 3 of 10 tests red before the upgrade\n- not-proven: order detail expanders — no order in the data\n";
[$code, $out] = $devIn('nosignal-ok.md', $report . $notProven);
check('developer: not-proven lines with a reason -> exit 3, each listed', $code === 3 && str_contains($out, 'not proven: PyzTest\\Zed\\Foo Business') && str_contains($out, 'not proven: order detail expanders — no order in the data'));
[$code, $out] = $devIn('nosignal-verified.md', str_replace('## Deprecations', "## Deprecations\n- order detail expanders: replaced, verified in the browser\n", $report) . $notProven);
check('developer: a not-proven subject called verified outside section 12 -> exit 1', $code === 1 && str_contains($out, 'called verified: order detail expanders'));
[$code] = $devIn('nosignal-notverified.md', str_replace('## Deprecations', "## Deprecations\n- order detail expanders: replaced, not verified (no order)\n", $report) . $notProven);
check('developer: "not verified" next to a not-proven subject passes', $code === 3);
[$code, $out] = $devIn('noreason.md', $report . "- not-proven: `PyzTest\\Zed\\Foo Business`\n");
check('developer: a not-proven line without a reason -> exit 1', $code === 1 && str_contains($out, 'without a subject or a reason'));
unlink($ds . '/codecept-baseline.txt');
$stan = static fn (int $n): string => $n === 0 ? " [OK] No errors\nexit 0\n" : " ------ ----\n  Line   src/Pyz/Zed/Foo/FooConfig.php\n ------ ----\n" . str_repeat("  12     PHPDoc tag @return has invalid value (): Unexpected token\n         🪪  phpDoc.parseError\n", $n) . " ------ ----\n\n [ERROR] Found $n errors\nexit 1\n";
put($ds . '/phpstan-baseline-run.txt', $stan(0));
put($ds . '/phpstan-final.txt', $stan(0));
[$code] = $devIn('stan-same.md', $report);
check('developer: PHPStan not above the Phase 0 baseline -> no open line needed', $code === 0);
put($ds . '/phpstan-final.txt', $stan(2));
[$code, $out] = $devIn('stan-up.md', $report);
check('developer: PHPStan above the Phase 0 baseline without an open line -> exit 1', $code === 1 && str_contains($out, 'open: phpstan — 2 errors in phpstan-final.txt, 0 in the Phase 0 baseline'));
[$code, $out] = $devIn('stan-open.md', $report . "- open: phpstan — 2 phpDoc.parseError in FooConfig.php, docblocks to fix\n");
check('developer: the open phpstan line -> exit 3, listed', $code === 3 && str_contains($out, 'open: phpstan'));
put($ds . '/phpstan-final.txt', " [ERROR] Found 1 error\n⚠️  Result is incomplete because of severe errors. ⚠️\nexit 1\n");
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $dp);
check('unproven: an incomplete final PHPStan run -> open line', str_contains($out, '- open: phpstan — phpstan-final.txt holds no complete result: the PHPStan result is incomplete'));

// --- developer: an applied change whose page or flow check was blocked is not proven ---
$up = project();
$us = $up . '/.spryker-upgrade/state';
put($us . '/lock-diff-report.json', json_encode(['major' => [['package' => 'spryker/a']]]));
put($us . '/failing-tests-baseline.txt', "FooTest::testBar\n");
foreach (['backoffice-smoke-report.json', 'storage-search-counts-report.json', 'verifier-report.md', 'tool-runs-final.json', 'security-fixes.md'] as $f) {
    put($us . '/' . $f, '[]');
}
put($us . '/codecept-final.txt', "OK (1 test, 1 assertion)\nexit 0\n");
put($us . '/api-smoke-baseline.json', json_encode(['notApplicable' => 'deploy.dev.yml names no Glue application']));
proof($us);
put($us . '/performance-fixes.json', json_encode(['pages' => ['order-page' => ['fixes' => [
    ['id' => 'order-page-2', 'status' => 'applied-unverified', 'checked' => 'storefront-account: order detail', 'reason' => 'no order in the database', 'accepted' => 'developer: checks it on staging'],
    ['id' => 'order-page-3', 'status' => 'applied', 'checked' => 'storefront-catalog: guest'],
]]]]));
put($us . '/deprecations.json', json_encode(['items' => [
    'Spryker\\Zed\\Sales\\Communication\\Plugin\\OldOrderExpanderPlugin' => ['usedIn' => ['x.php'], 'decision' => 'apply', 'check' => ['result' => 'blocked', 'flow' => 'storefront order detail', 'reason' => 'no order in the database', 'evidence' => 'e']],
    'Spryker\\Zed\\Cart\\Communication\\Plugin\\PassedPlugin' => ['usedIn' => ['x.php'], 'decision' => 'apply', 'check' => ['result' => 'passed', 'flow' => 'cart', 'reason' => '', 'evidence' => 'e']],
]]));
$devUp = fn (string $name, string $text): array => (put($up . '/' . $name, $text) ?? true) ? run_script('check-upgrade-report.php', ['developer', $up . '/' . $name], $up) : [];
$detail = static fn (): string => (string)file_get_contents($us . '/report-check.txt');
[$code, $out] = run_script('check-upgrade-report.php', ['unproven'], $up);
check('unproven: an applied-unverified performance fix and a swap with a blocked check -> not-proven lines', $code === 1
    && str_contains($out, '- not-proven: order-page-2 — performance fix applied, storefront-account: order detail not checked: no order in the database')
    && str_contains($out, '- not-proven: OldOrderExpanderPlugin — plugin stack swapped, storefront order detail not checked: no order in the database')
    && !str_contains($out, 'order-page-3') && !str_contains($out, 'PassedPlugin'));
[$code] = $devUp('unverified-missing.md', $report);
check('developer: no not-proven line for them -> exit 1', $code === 1 && str_contains($detail(), 'not-proven line missing in "What is proven": - not-proven: order-page-2') && str_contains($detail(), '- not-proven: OldOrderExpanderPlugin'));
$unverifiedLines = "- not-proven: `order-page-2` — no order in the database\n- not-proven: OldOrderExpanderPlugin — no order in the database\n";
[$code, $out] = $devUp('unverified-ok.md', $report . $unverifiedLines);
check('developer: both not-proven lines -> exit 3, each listed', $code === 3 && str_contains($out, 'not proven: order-page-2') && str_contains($out, 'not proven: OldOrderExpanderPlugin'));
[$code] = $devUp('unverified-verified.md', str_replace('## Performance fixes', "## Performance fixes\n- order-page-2: applied, verified on the order page\n", $report) . $unverifiedLines);
check('developer: an applied-unverified fix called verified -> exit 1', $code === 1 && str_contains($detail(), 'called verified: order-page-2'));
[$code] = $devUp('swap-verified.md', str_replace('## Deprecations', "## Deprecations\n- `Spryker\\Zed\\Sales\\Communication\\Plugin\\OldOrderExpanderPlugin` swapped and verified\n", $report) . $unverifiedLines);
check('developer: the swap called verified by its full class name -> exit 1', $code === 1 && str_contains($detail(), 'called verified: OldOrderExpanderPlugin'));

// --- handover: the release notes of every release after the installed one, up to the target ---
$rn = project();
$rns = $rn . '/.spryker-upgrade/state';
put($rn . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.0.0'], ['name' => 'spryker-feature/spryker-core', 'version' => '202606.0']]]));
put($rns . '/composer.lock.before', json_encode(['packages' => [['name' => 'spryker-feature/spryker-core', 'version' => '202512.0']]]));
put($rns . '/feature-releases.txt', "name     : spryker-feature/spryker-core\nversions : * 202606.0, 202604.0, 202602.0, 202512.0, 202507.0, 202507.0-beta, dev-master\n");
$url = static fn (string $r): string => "https://docs.spryker.com/docs/about/all/releases/product-and-code-releases/release-notes-$r.html";
$notes = "## 6. New Spryker features\n\nRelease notes 202512.0 -> 202606.0:\n\n| Release | Release notes |\n|---|---|\n"
    . '| 202602.0 | ' . $url('202602.0') . " |\n"
    . "| 202604.0 | not found: the release notes index and the docs search name no page for this release |\n"
    . '| 202606.0 | [Release notes 202606.0](' . $url('202606.0') . ") |\n";
$handover = fn (string $name, string $text): array => (put($rn . '/' . $name, $text) ?? true) ? run_script('check-upgrade-report.php', ['handover', $rn . '/' . $name], $rn) : [];
[$code, $out] = $handover('rn.md', $notes);
check('release notes: every release in the range with a URL or "not found: <what was tried>" passes', $code === 0);
if ($code !== 0) { echo $out; }
$htmlNotes = '<h2>6. New Spryker features</h2><p>Release notes 202512.0 -&gt; 202606.0:</p><table><tr><th>Release</th><th>Release notes</th></tr>'
    . '<tr><td>202602.0</td><td><a href="' . $url('202602.0') . '">' . $url('202602.0') . '</a></td></tr>'
    . '<tr><td>202604.0</td><td>not found: the docs search names no page</td></tr>'
    . '<tr><td>202606.0</td><td>' . $url('202606.0') . '</td></tr></table>';
[$code] = $handover('rn.html', $htmlNotes);
check('release notes: the HTML form with the URL as link text passes', $code === 0);
[$code, $out] = $handover('rn-missing.md', preg_replace('/^\| 202604\.0 .*\n/m', '', $notes));
check('release notes: a release of the range missing -> exit 1, named', $code === 1 && str_contains($out, 'release 202604.0'));
[$code, $out] = $handover('rn-nourl.md', str_replace('not found: the release notes index and the docs search name no page for this release', 'read', $notes));
check('release notes: a release with neither a URL nor "not found: ..." -> exit 1', $code === 1 && str_contains($out, 'release 202604.0'));
[$code, $out] = $handover('rn-empty.md', str_replace('not found: the release notes index and the docs search name no page for this release', 'not found:', $notes));
check('release notes: "not found:" without what was tried -> exit 1', $code === 1 && str_contains($out, 'release 202604.0'));
[$code, $out] = $handover('rn-before.md', '| 202602.0 | ' . $url('202602.0') . " |\n\n" . preg_replace('/^\| 202602\.0 .*\n/m', '', $notes));
check('release notes: an entry before the "Release notes" line does not count', $code === 1 && str_contains($out, 'release 202602.0'));
[$code, $out] = $handover('rn-noline.md', str_replace('Release notes 202512.0 -> 202606.0:', 'Releases:', $notes));
check('release notes: no "Release notes <installed> -> <target>" line -> exit 1', $code === 1 && str_contains($out, 'no line "Release notes'));
[$code, $out] = $handover('rn-late.md', str_replace('202512.0 -> 202606.0', '202602.0 -> 202606.0', $notes));
check('release notes: a range that starts after the installed release -> exit 1', $code === 1 && str_contains($out, 'composer.lock.before has spryker-feature/* 202512.0'));
[$code] = $handover('rn-arrow.md', str_replace('202512.0 -> 202606.0', '202512.0 → 202606.0', $notes));
check('release notes: the arrow "→" also separates the range', $code === 0);
put($rns . '/feature-releases.txt', json_encode(['name' => 'spryker-feature/spryker-core', 'versions' => ['202606.0', '202604.0', '202602.0', '202512.0']]));
[$code] = $handover('rn.md', $notes);
check('release notes: the JSON form of composer show is read', $code === 0);
put($rns . '/feature-releases.txt', "versions : 202604.0, 202602.0, 202512.0\n");
[$code, $out] = $handover('rn.md', $notes);
check('release notes: a release list without the target release -> exit 1', $code === 1 && str_contains($out, 'has no release 202606.0'));
unlink($rns . '/feature-releases.txt');
[$code, $out] = $handover('rn.md', $notes);
check('release notes: no release list -> exit 1, names the composer show command', $code === 1 && str_contains($out, 'composer show --all spryker-feature/spryker-core'));
put($rns . '/feature-releases.txt', "versions : 202606.0, 202604.0, 202602.0, 202512.0\n");
unlink($rns . '/composer.lock.before');
[$code, $out] = $handover('rn.md', $notes);
check('release notes: no composer.lock.before -> exit 1', $code === 1 && str_contains($out, 'composer.lock.before'));
put($rns . '/composer.lock.before', json_encode(['packages' => [['name' => 'spryker-feature/spryker-core', 'version' => '202606.0']]]));
[$code] = $handover('rn-none.md', "nothing\n");
check('release notes: no release after the installed one -> no line needed', $code === 0);

exit($failures === 0 ? 0 : 1);

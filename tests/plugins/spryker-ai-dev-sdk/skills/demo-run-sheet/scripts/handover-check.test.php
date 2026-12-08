<?php

declare(strict_types=1);

/** Tests for handover-check.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/demo-run-sheet/scripts/handover-check.test.php */

const SKILL = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/demo-run-sheet';

require SKILL . '/scripts/handover-check.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

// The Markdown form of the template is the passing report.
preg_match('/```markdown\n(.*?)\n```/s', (string) file_get_contents(SKILL . '/references/template.md'), $m);
$good = $m[1];

$dir = sys_get_temp_dir() . '/hc-test-' . bin2hex(random_bytes(4));
mkdir($dir . '/.ai-dev', 0775, true);
file_put_contents($dir . '/composer.json', '{}');
$write = static fn (string $name, string $text) => file_put_contents($dir . '/.ai-dev/' . $name, $text);
$write('demo-handover-report.md', $good);
$write('rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n"
    . "| B1 | Anna orders up to €500: placed directly | pass |\n"
    . "| B2 | Anna orders above €500: approval by Paul | pass |\n"
    . "| B3 | Delivery cost per item | gap: not built |\n"
    . "| B4 | Reset before the rehearsal and before the meeting | pass |\n");

[$code, $out] = hc_run($dir, 'structure', null, null);
check('structure: the template passes', $code === 0);
[$code, $out] = hc_run($dir, 'all', null, null);
check('all: template and matching rehearsal pass', $code === 0);

$bad = str_replace(['## 4. Categories', '| Reset before the rehearsal and before the meeting | Run the full install of the demo environment: the accounts, prices and prepared carts come back, and everything created while testing is gone. | Ready |', 'Configured: standard roles'], ['## 4. Things', '| **Environment** | | |', 'standard roles'], $good);
$write('bad.md', $bad);
[$code, $out] = hc_run($dir, 'structure', '.ai-dev/bad.md', null);
check('structure: a renamed section and a missing label fail', $code === 1 && str_contains($out, 'categories') && str_contains($out, 'no label'));
$write('bad2.md', str_replace('| Ready |', '| Done |', $good));
[$code, $out] = hc_run($dir, 'structure', '.ai-dev/bad2.md', null);
check('structure: a status outside the five fails', $code === 1 && str_contains($out, '"Done"'));

$write('bad3.md', str_replace("| Anna orders above €500: approval by Paul |", "| Anna orders above 500 euro |", $good));
[$code, $out] = hc_run($dir, 'points', '.ai-dev/bad3.md', null);
check('points: a reworded requirement fails', $code === 1 && str_contains($out, 'not in the demo points'));
[$code] = hc_run($dir, 'points', null, null);
check('points: the matching report passes', $code === 0);

$write('bad4.md', str_replace('| Delivery cost per item | The brief asks', '| Delivery cost per item | The brief asks', preg_replace('/\| Not built \|/', '| Ready |', $good)));
[$code, $out] = hc_run($dir, 'status', '.ai-dev/bad4.md', null);
check('status: a gap shown as Ready fails', $code === 1 && str_contains($out, 'Delivery cost'));
[$code] = hc_run($dir, 'status', null, null);
check('status: matching statuses pass', $code === 0);
[$code] = hc_run($dir, 'status', null, '.ai-dev/none.md');
check('status without a rehearsal file: exit 2', $code === 2);

$html = '<h1>X</h1><h2>1. Environment</h2><table><tr><th>What</th><th>Link</th><th>Note</th></tr><tr><td>Shop</td><td>a</td><td>b</td></tr></table>';
check('html is read as Markdown rows', str_contains(hc_normalise($html), "## 1. Environment") && count(hc_sections(hc_normalise($html))[0]['rows']) === 2);

exit($failures === 0 ? 0 : 1);

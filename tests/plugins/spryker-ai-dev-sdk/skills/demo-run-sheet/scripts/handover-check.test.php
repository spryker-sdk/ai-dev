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

// --- the CHECK-demo cases ---
/** The template as HTML, written the way references/output-format.md shows: <b> group cells with colspan, <span> statuses. */
function to_html(string $md): string
{
    $out = '<!doctype html><html><body>';
    $table = false;
    foreach (explode("\n", $md) as $line) {
        if (preg_match('/^\|[\s:|-]+\|$/', $line)) {
            continue;
        }
        if (str_starts_with($line, '|')) {
            $cells = array_map('trim', explode('|', trim($line, '| ')));
            $out .= ($table ? '' : '<table>') . '<tr>';
            $tag = $table ? 'td' : 'th';
            $table = true;
            $bold = static fn (string $c): string => (string) preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $c);
            if (str_starts_with($cells[0], '**') && implode('', array_slice($cells, 1)) === '') {
                $out .= '<td colspan="' . count($cells) . '" style="border:1px solid #999;">' . $bold($cells[0]) . '</td>';
            } else {
                foreach ($cells as $i => $c) {
                    $c = (string) preg_replace('/\[([^\]]+)\]\(([^)]+)\)/', '<a href="$2">$1</a>', $c);
                    $c = $i === 2 && $tag === 'td' ? (string) preg_replace('/^(Ready, with a note|Ready|Not yet tested|Not built yet|Not built)(:)?\s*/', '<span style="font-weight:bold;">$1</span> ', $c) : $c;
                    $out .= "<{$tag} style=\"border:1px solid #999;\">" . ($i === 0 && $tag === 'td' ? '<b>' . $c . '</b>' : $bold($c)) . "</{$tag}>";
                }
            }
            $out .= '</tr>';
            continue;
        }
        if ($table) {
            $out .= '</table>';
            $table = false;
        }
        $out .= match (true) {
            str_starts_with($line, '## ') => '<h2>' . substr($line, 3) . '</h2>',
            str_starts_with($line, '# ') => '<h1>' . substr($line, 2) . '</h1>',
            str_starts_with($line, '- ') => '<ul><li>' . substr($line, 2) . '</li></ul>',
            trim($line) === '' => '',
            default => '<p>' . $bold2 = preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $line) . '</p>',
        };
    }

    return $out . ($table ? '</table>' : '') . '</body></html>';
}
$rehearsal3 = "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n"
    . "| B1 | Anna orders up to €500: placed directly | pass |\n"
    . "| B2 | Anna orders above €500: approval by Paul | pass |\n"
    . "| B3 | Delivery cost per item | gap: not per item |\n";
$write('reh3.md', $rehearsal3);
$write('report.html', to_html($good));
[$code, $out] = hc_run($dir, 'all', '.ai-dev/report.html', '.ai-dev/reh3.md');
check('HTML as output-format.md writes it (<b> group rows, spans): all passes', $code === 0);
$write('report-pipe.html', str_replace('Log in as Anna Buyer', 'Log in | then buy as Anna Buyer', to_html($good)));
[$code, $out] = hc_run($dir, 'all', '.ai-dev/report-pipe.html', '.ai-dev/reh3.md');
check('HTML: a `|` inside a cell stays in its cell', $code === 0);
$write('report-strong.html', str_replace(['<b>', '</b>'], ['<strong>', '</strong>'], to_html($good)));
[$code] = hc_run($dir, 'all', '.ai-dev/report-strong.html', '.ai-dev/reh3.md');
check('HTML with <strong> in place of <b>: all passes', $code === 0);

[$code, $out] = hc_run($dir, 'all', null, '.ai-dev/reh3.md');
check('the Environment reset row is not compared with the brief (rehearsal without a reset beat)', $code === 0);
$write('no-env-row.md', preg_replace('/\| Reset before the rehearsal[^\n]*\n/', '', $good));
[$code, $out] = hc_run($dir, 'structure', '.ai-dev/no-env-row.md', null);
check('an Environment group without a row is a finding', $code === 1 && str_contains($out, 'Environment group has no row'));

foreach (['| Not built |' => '| Not builtin |', '| Ready |' => '| Readyish |', 'Configured: standard roles' => 'Configuredx: standard roles', 'Custom: extension' => 'Customized extension'] as $from => $to) {
    $write('prefix.md', str_replace($from, $to, $good));
    [$code] = hc_run($dir, 'structure', '.ai-dev/prefix.md', null);
    check("prefix match refused: {$to}", $code === 1);
}
$write('passed.md', str_replace('| B1 | Anna orders up to €500: placed directly | pass |', '| B1 | Anna orders up to €500: placed directly | passed? not really |', $rehearsal3));
[$code, $out] = hc_run($dir, 'status', null, '.ai-dev/passed.md');
check('a rehearsal result outside the four forms is a finding', $code === 1 && str_contains($out, 'passed? not really'));

$write('gap-untested.md', str_replace('| Not built |', '| Not yet tested |', $good));
[$code, $out] = hc_run($dir, 'status', '.ai-dev/gap-untested.md', '.ai-dev/reh3.md');
check('a gap beat shown as "Not yet tested" fails', $code === 1 && str_contains($out, 'Delivery cost'));
$write('reworded.md', str_replace('| Anna orders up to €500: placed directly |', '| Anna orders up to 500: placed directly |', str_replace('| Ready |', '| Not built |', $good)));
[$code, $out] = hc_run($dir, 'status', '.ai-dev/reworded.md', '.ai-dev/reh3.md');
check('status alone: a point with no matching beat is a finding', $code === 1 && str_contains($out, 'no beat with this text'));
$twice = preg_replace('/(\| Anna orders up to €500: placed directly \|[^\n]*\n)/', '$1$1', $good, 1);
$write('twice.md', $twice);
[$code, $out] = hc_run($dir, 'points', '.ai-dev/twice.md', '.ai-dev/reh3.md');
check('a duplicate point is named as twice, not as an order problem', $code === 1 && str_contains($out, 'demo point twice: anna orders up to €500') && !str_contains($out, 'another order'));

// --- the command line and the paths ---
$cli = static function (string $cwd, array $args): array {
    $p = proc_open(array_merge([PHP_BINARY, SKILL . '/scripts/handover-check.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return [proc_close($p), (string) $out];
};
[$code, $out] = $cli($dir, ['points', '--rehearsal']);
check('--rehearsal without a value: exit 2, named', $code === 2 && str_contains($out, '--rehearsal needs a value'));
[$code, $out] = $cli($dir, ['points', '--rehersal', 'x.md']);
check('an unknown option: exit 2', $code === 2 && str_contains($out, 'Unknown option'));
$outside = sys_get_temp_dir() . '/hc-outside-' . bin2hex(random_bytes(4));
mkdir($outside);
file_put_contents($outside . '/report.md', $good);
[$code, $out] = $cli($dir, ['all', '../' . basename($outside) . '/report.md']);
check('a report outside the project: exit 2', $code === 2 && str_contains($out, 'outside the project'));
$linked = sys_get_temp_dir() . '/hc-link-' . bin2hex(random_bytes(4));
mkdir($linked);
file_put_contents($linked . '/composer.json', '{}');
symlink($outside, $linked . '/.ai-dev');
[$code, $out] = $cli($linked, ['all', '.ai-dev/report.md']);
check('a symlinked .ai-dev outside the project: exit 2, nothing written there', $code === 2 && !is_file($outside . '/handover-check.txt'));

// --- markers and the skeleton mode ---
$write('marker.md', str_replace('| Ready |', '| <write: Ready or Not yet tested> |', $good));
[$code, $out] = hc_run($dir, 'structure', '.ai-dev/marker.md', null);
check('structure: a report with a <write: …> marker fails', $code === 1 && str_contains($out, 'marker'));
$write('marker.html', str_replace('Log in as Anna Buyer', '&lt;write: the clicks&gt;', to_html($good)));
[$code, $out] = hc_run($dir, 'all', '.ai-dev/marker.html', '.ai-dev/reh3.md');
check('all: an HTML report with an escaped marker fails', $code === 1 && str_contains($out, 'marker'));

$sk = sys_get_temp_dir() . '/hc-skel-' . bin2hex(random_bytes(4));
mkdir($sk . '/.ai-dev', 0775, true);
file_put_contents($sk . '/composer.json', '{}');
file_put_contents($sk . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n"
    . "| B1 | Anna orders up to €500: placed directly | pass |\n"
    . "| B2 | Anna orders above €500: approval by Paul | blocked: approver login timed out |\n"
    . "| B3 | Delivery cost per item | gap: not per item |\n");
file_put_contents($sk . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: PASS order placed without approval\nVERDICT B2: BLOCKED login timed out\nVERDICT B3: FAIL cost per delivery\n");
file_put_contents($sk . '/.ai-dev/demo-prep.md', "---\nup_front:\n  handover_format: markdown\n---\n## Needs\n\n### B1 — Direct order\nproducts: X\n\n### B2 — Approval\n\n### B3 — Delivery cost\n");
/** The skeleton with every marker filled: a status marker with a status, a label marker with a label, any other with text. */
$fill = static fn (string $text): string => (string) preg_replace(
    ['/(?:<|&lt;)write: Not built, Not built yet or Ready, with a note(?:>|&gt;)/', '/(?:<|&lt;)write: Ready, or Not yet tested: why(?:>|&gt;)/', '/(?:<|&lt;)write: Standard, Configured[^>&]*(?:>|&gt;)/', '/(?:<|&lt;)write: [^>&]*(?:>|&gt;)/'],
    ['Not built', 'Ready', 'Configured: x', 'x'],
    $text,
);
[$code, $out] = $cli($sk, ['skeleton']);
$md = (string) @file_get_contents($sk . '/.ai-dev/demo-handover-report.md');
check('skeleton: handover_format markdown writes the .md report, exit 0', $code === 0 && $md !== '' && str_contains($out, '3 demo point(s), 1 Ready'));
check('skeleton: pass with PASS is Ready, blocked is Not yet tested with its reason, the gap is a marker', str_contains($md, '| Anna orders up to €500: placed directly | <write: the clicks') && str_contains($md, '| Not yet tested: approver login timed out |') && str_contains($md, '| <write: Not built, Not built yet or Ready, with a note>: not per item |') && str_contains($md, 'verifier PASS: order placed without approval'));
[$code, $out] = hc_run($sk, 'all', null, null);
check('skeleton: the unfilled report fails the check on its markers', $code === 1 && str_contains($out, 'marker'));
file_put_contents($sk . '/.ai-dev/demo-handover-report.md', $fill($md));
[$code, $out] = hc_run($sk, 'all', null, null);
check('skeleton: the filled Markdown report passes structure, points and status', $code === 0);
[$code, $out] = $cli($sk, ['skeleton']);
check('skeleton: an existing report is kept without --force (exit 2)', $code === 2 && str_contains($out, '--force') && !str_contains((string) file_get_contents($sk . '/.ai-dev/demo-handover-report.md'), '<write:'));
[$code, $out] = $cli($sk, ['skeleton', '--out', '.ai-dev/skeleton.html']);
$html = (string) @file_get_contents($sk . '/.ai-dev/skeleton.html');
check('skeleton --out .html writes HTML with escaped markers and status spans', $code === 0 && str_contains($html, '&lt;write:') && !str_contains($html, '<write:') && str_contains($html, 'font-weight:bold;padding:2px 6px;">Ready</span>'));
file_put_contents($sk . '/.ai-dev/skeleton.html', $fill($html));
[$code, $out] = hc_run($sk, 'all', '.ai-dev/skeleton.html', null);
check('skeleton: the filled HTML report passes structure, points and status', $code === 0);

file_put_contents($sk . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: FAIL order not placed\n");
file_put_contents($sk . '/.ai-dev/demo-prep.md', "## Needs\n\n### B1 — Direct order\n### B2 — Approval\n### B3 — Delivery cost\n### B4 — Quick order\n");
[$code, $out] = $cli($sk, ['skeleton', '--out', '.ai-dev/cover.md']);
$md = (string) @file_get_contents($sk . '/.ai-dev/cover.md');
check('skeleton: pass with a FAIL verdict is a status marker', str_contains($md, '| <write: status; the rehearsal result is pass, verifier FAIL: order not placed; walk the beat again> |'));
check('skeleton: a need with no beat is named and gets a marker row', $code === 0 && str_contains($out, 'need B4 has no beat') && str_contains($md, '<write: the requirement of need B4 Quick order'));
[$code, $out] = $cli($sk, ['skeleton', '--out', '../x.md']);
check('skeleton: an --out outside the project is refused (exit 2)', $code === 2 && str_contains($out, 'outside the project'));
[$code, $out] = $cli($sk, ['skeleton', '--rehearsal', '.ai-dev/none.md', '--out', '.ai-dev/none-out.md']);
check('skeleton: no rehearsal is exit 2', $code === 2 && !is_file($sk . '/.ai-dev/none-out.md'));
file_put_contents($sk . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: FAIL order not placed\nVERDICT B2: BLOCKED login timed out\nVERDICT B3: FAIL cost per delivery\n");
file_put_contents($sk . '/.ai-dev/rehearsal-rewalk-report.md', "VERDICT B1: PASS order placed after the fix\n");
[$code, $out] = $cli($sk, ['skeleton', '--out', '.ai-dev/rewalk.md']);
$md = (string) @file_get_contents($sk . '/.ai-dev/rewalk.md');
check('skeleton: first walk FAIL, re-walk PASS: Ready with the re-walk verdict', $code === 0 && str_contains($md, '| Anna orders up to €500: placed directly | <write: the clicks in order: account and login, page link, values, what the customer sees; verifier re-walk PASS: order placed after the fix> | Ready |'));
check('skeleton: a beat only in the first walk keeps its verdict', str_contains($md, 'verifier BLOCKED: login timed out') && str_contains($md, 'verifier FAIL: cost per delivery'));
[$code, $out] = $cli($sk, ['skeleton', '--out', '.ai-dev/rewalk2.md', '--rewalk', '.ai-dev/none.md']);
check('skeleton: --rewalk names another file; a missing one is not read', $code === 0 && str_contains((string) file_get_contents($sk . '/.ai-dev/rewalk2.md'), 'verifier FAIL: order not placed'));
[$code, $out] = $cli($sk, ['structure', '--out', 'x.md']);
check('--out outside the skeleton mode is an unknown option', $code === 2 && str_contains($out, 'Unknown option'));
check('needs: a title with "Å" (byte 0x85) stays one line', hc_needs("## Needs\n### B1 — Århus\n") === ['B1' => 'Århus']);

exit($failures === 0 ? 0 : 1);

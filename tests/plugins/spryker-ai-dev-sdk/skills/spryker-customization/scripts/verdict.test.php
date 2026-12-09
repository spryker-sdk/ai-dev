<?php

declare(strict_types=1);

/** Tests for verdict.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts/verdict.test.php */

require __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts/verdict.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

$dir = sys_get_temp_dir() . '/verdict-test-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/pass.md', "## Environment caveats\nnone — checked\n\nVERDICT 1: PASS\nVERDICT 2: PASS screenshot\n");
file_put_contents($dir . '/fail.md', "VERDICT 1: PASS\nVERDICT 2: BLOCKED login failed\nVERDICT 3: FAIL 500\n");
file_put_contents($dir . '/none.md', "AC 1 passes, I think.\n");

[$code] = vd_check($dir . '/pass.md', 2);
check('all PASS: exit 0', $code === 0);
[$code, $out] = vd_check($dir . '/fail.md', null);
check('BLOCKED and FAIL: exit 1, both named', $code === 1 && str_contains($out, 'AC 2: BLOCKED') && str_contains($out, 'AC 3: FAIL'));
[$code] = vd_check($dir . '/pass.md', 3);
check('fewer verdicts than expected: exit 1', $code === 1);
[$code, $out] = vd_check($dir . '/none.md', null);
check('free text without a VERDICT line: exit 1', $code === 1 && str_contains($out, 'no `VERDICT'));
[$code] = vd_check($dir . '/missing.md', null);
check('no report file: exit 2', $code === 2);

foreach (['ac-prefix' => "VERDICT 1: PASS\nVERDICT AC1: PASS\n", 'letter' => "VERDICT 1: PASS\nVERDICT 1a: PASS\n"] as $case => $text) {
    file_put_contents($dir . "/$case.md", $text);
    [$code, $out] = vd_check($dir . "/$case.md", 2);
    check("two ids for one AC ($case) do not satisfy --expect 2", $code === 1 && str_contains($out, 'no verdict for AC 2'));
}
file_put_contents($dir . '/secret.md', "VERDICT 1: FAIL login with password=Hunter2xyz failed\n");
[, $out] = vd_check($dir . '/secret.md', null);
check('a password in a reason is printed as ***', !str_contains($out, 'Hunter2xyz'));
$p = proc_open([PHP_BINARY, __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts/verdict.php', ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir);
$o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
check('an empty argument gives no PHP warning', proc_close($p) === 2 && !str_contains($o, 'Warning'));

foreach (['AC prefix' => "VERDICT AC1: PASS a\nVERDICT AC2: PASS b\n", 'leading zero' => "VERDICT 01: PASS a\nVERDICT 02: PASS b\n"] as $case => $text) {
    file_put_contents($dir . '/n5.md', $text);
    [$code, $out] = vd_check($dir . '/n5.md', 2);
    check("--expect 2 accepts the ids written as '$case'", $code === 0);
}

file_put_contents($dir . '/r8.md', "VERDICT 1: FAIL x\nVERDICT AC1: PASS y\nVERDICT 2: PASS z\n");
[$code, $out] = vd_check($dir . '/r8.md', 2);
check('1 and AC1 are one AC; the later PASS counts', $code === 0 && str_contains($out, 'Verdicts: 2 AC(s), 2 PASS'));

exit($failures === 0 ? 0 : 1);

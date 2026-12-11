<?php

declare(strict_types=1);

/** Zero-dependency test for the size limits and harness tokens of bin/lint-plugins.php. */

const LINT_SCRIPT = __DIR__ . '/../../bin/lint-plugins.php';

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

$base = sys_get_temp_dir() . '/lint_plugins_' . getmypid();
$caseNumber = 0;

function write(string $path, string $contents): void
{
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $contents);
}

/** Text of exactly $length characters, in lines, with no harness tokens. */
function filler(int $length): string
{
    $text = '';

    while (strlen($text) < $length) {
        $text .= str_repeat('a', 79) . "\n";
    }

    return substr($text, 0, $length);
}

function skill(string $name, string $description, int $bytes = 0): string
{
    $head = sprintf("---\nname: %s\ndescription: %s\n---\n", $name, $description);

    return $head . filler(max(0, $bytes - strlen($head)));
}

function agent(string $name, int $bodyChars): string
{
    return sprintf("---\nname: %s\ndescription: Helper agent.\n---\n", $name) . filler($bodyChars);
}

/**
 * A fresh tree with one plugin "demo", one skill "alpha" and one agent "helper" that passes the lint.
 * $files maps paths below the tree root to contents; they replace or add files.
 */
function fixture(array $files = []): string
{
    global $base, $caseNumber;
    $root = sprintf('%s/case%d', $base, ++$caseNumber);

    write($root . '/.claude-plugin/marketplace.json', json_encode([
        'name' => 'fixture',
        'description' => 'Fixture marketplace.',
        'owner' => ['name' => 'Fixture'],
        'plugins' => [['name' => 'demo', 'description' => 'Demo plugin.', 'version' => '1.0.0', 'source' => './plugins/demo']],
    ]));
    write($root . '/plugins/demo/.claude-plugin/plugin.json', json_encode([
        'name' => 'demo',
        'version' => '1.0.0',
        'description' => 'Demo plugin.',
        'author' => ['name' => 'Fixture'],
        'license' => 'MIT',
    ]));
    write($root . '/plugins/demo/skills/alpha/SKILL.md', skill('alpha', 'Use when testing the lint.'));
    write($root . '/plugins/demo/agents/helper.agent.md', agent('helper', 100));
    @mkdir($root . '/bin', 0777, true);

    foreach ($files as $path => $contents) {
        write($root . '/' . $path, $contents);
    }

    return $root;
}

/** @return array{0: int, 1: string} exit code and output */
function lint(string $root, string ...$options): array
{
    $command = array_merge([PHP_BINARY, LINT_SCRIPT, '--root=' . $root], $options);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

$skillPath = 'plugins/demo/skills/alpha/SKILL.md';
$agentPath = 'plugins/demo/agents/helper.agent.md';
$limits = 'bin/lint-plugins-limits.txt';

// --- base fixture -------------------------------------------------------------
[$exit, $out] = lint(fixture());
check('base fixture passes with no warnings', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

// --- 1. description length ----------------------------------------------------
[$exit, $out] = lint(fixture([$skillPath => skill('alpha', str_repeat('d', 200))]));
check('description of 200 characters passes', $exit === 0, $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', str_repeat('d', 201))]));
check('description of 201 characters fails', $exit === 1 && str_contains($out, 'description is 201 characters; the limit is 200'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', str_repeat('é', 200))]));
check('description length counts characters, not bytes', $exit === 0, $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use ✅ ' . str_repeat('d', 200))]));
check('a frontmatter line with "✅" (byte 0x85) is read whole', $exit === 1 && str_contains($out, 'description is 206 characters; the limit is 200'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', str_repeat('é', 800)), $limits => "$skillPath|description|800\n"]));
check('the 1024 and 1536 description checks count characters, not bytes', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', str_repeat('é', 1100)), $limits => "$skillPath|description|1100\n"]));
check('a description of 1100 multi-byte characters warns with its character count', $exit === 0 && str_contains($out, 'description is 1100 characters; every listing'), $out);

// --- 2. total of all descriptions -----------------------------------------------
$skills = static function (int $number): array {
    $files = [];

    for ($i = 0; $i < $number; $i++) {
        $files[sprintf('plugins/demo/skills/s%02d/SKILL.md', $i)] = skill(sprintf('s%02d', $i), str_repeat('d', 200));
    }

    return $files;
};

// "alpha" adds 26 characters: 39 x 200 + 26 = 7826; 40 x 200 + 26 = 8026.
[$exit, $out] = lint(fixture($skills(39)));
check('descriptions total of 7826 characters passes', $exit === 0, $out);

[$exit, $out] = lint(fixture($skills(40)));
check(
    'descriptions total of 8026 characters fails',
    $exit === 1 && str_contains($out, 'plugins/demo: the total of all skill descriptions is 8026 characters; the limit is 8000'),
    $out,
);

// --- 3. SKILL.md size -------------------------------------------------------------
[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 20480)]));
check('SKILL.md of 20480 bytes passes with no warning', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 20481)]));
check('SKILL.md of 20481 bytes warns and exits 0', $exit === 0 && str_contains($out, 'SKILL.md is 20481 bytes'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 30720)]));
check('SKILL.md of 30720 bytes warns and exits 0', $exit === 0 && str_contains($out, 'SKILL.md is 30720 bytes'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 30721)]));
check('SKILL.md of 30721 bytes fails', $exit === 1 && str_contains($out, 'SKILL.md is 30721 bytes; the limit is 30720'), $out);

// --- 4. agent body --------------------------------------------------------------
[$exit, $out] = lint(fixture([$agentPath => agent('helper', 30000)]));
check('agent body of 30000 characters passes', $exit === 0, $out);

[$exit, $out] = lint(fixture([$agentPath => agent('helper', 30001)]));
check('agent body of 30001 characters fails', $exit === 1 && str_contains($out, 'agent body is 30001 characters; the limit is 30000'), $out);

// --- 4a. agent frontmatter: disallowedTools ----------------------------------------
$agentWith = static fn (string $line): string => sprintf("---\nname: helper\ndescription: Helper agent.\n%s\n---\n", $line) . filler(100);

[$exit, $out] = lint(fixture([$agentPath => $agentWith('disallowedTools: Write, Edit, NotebookEdit, Skill')]));
check('disallowedTools with known tool names passes', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

[$exit, $out] = lint(fixture([$agentPath => $agentWith('disallowedTools: Write, Delete')]));
check('disallowedTools with an unknown tool name fails', $exit === 1 && str_contains($out, 'names the unknown tool "Delete"'), $out);

[$exit, $out] = lint(fixture([$agentPath => $agentWith("disallowedTools:\n  - Write")]));
check('disallowedTools as a YAML block list fails', $exit === 1 && str_contains($out, '"disallowedTools" is empty'), $out);

[$exit, $out] = lint(fixture([$agentPath => $agentWith('tools: Read, Grep')]));
check('tools stays forbidden on an agent', $exit === 1 && str_contains($out, 'frontmatter key "tools" is not portable'), $out);

// --- 5. headings of large reference files -----------------------------------------
$reference = 'plugins/demo/skills/alpha/references/big.md';
$headed = static fn (int $headings, int $bytes, string $prefix = ''): string => $prefix
    . str_repeat("## Section\n", $headings)
    . filler($bytes - strlen($prefix) - 11 * $headings);

[$exit, $out] = lint(fixture([$reference => $headed(2, 10241)]));
check('reference of 10241 bytes with 2 headings warns and exits 0', $exit === 0 && str_contains($out, 'reference is 10241 bytes with 2 headings'), $out);

[$exit, $out] = lint(fixture([$reference => $headed(3, 10241)]));
check('reference of 10241 bytes with 3 headings passes with no warning', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

[$exit, $out] = lint(fixture([$reference => $headed(2, 10240)]));
check('reference of 10240 bytes with 2 headings passes with no warning', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

[$exit, $out] = lint(fixture([$reference => $headed(2, 10241, "```\n# comment\n```\n")]));
check('a heading inside a code fence does not count', $exit === 0 && str_contains($out, 'with 2 headings'), $out);

[$exit, $out] = lint(fixture(['plugins/demo/skills/alpha/README.md' => $headed(0, 12000)]));
check('README.md is not a reference file', $exit === 0 && str_contains($out, '(0 warnings)'), $out);

// --- 6. harness-only wording --------------------------------------------------------
foreach (['run_in_background', 'Base directory for this skill'] as $token) {
    $body = skill('alpha', 'Use when testing.') . "Use $token here.\n";

    [$exit, $out] = lint(fixture([$skillPath => $body]));
    check(sprintf('"%s" fails without an allow entry', $token), $exit === 1 && str_contains($out, sprintf('1x "%s"', $token)), $out);

    [$exit, $out] = lint(fixture([$skillPath => $body, 'bin/lint-plugins-allow.txt' => "$skillPath|$token|1\n"]));
    check(sprintf('"%s" passes at its allow count', $token), $exit === 0, $out);

    [$exit, $out] = lint(fixture([$skillPath => $body . "And $token again.\n", 'bin/lint-plugins-allow.txt' => "$skillPath|$token|1\n"]));
    check(sprintf('"%s" fails above its allow count', $token), $exit === 1 && str_contains($out, 'the allowlist pins 1'), $out);
}

// --- size allowances --------------------------------------------------------------
$big = skill('alpha', 'Use when testing.', 31000);

[$exit, $out] = lint(fixture([$skillPath => $big, $limits => "$skillPath|skill-size|31000\n"]));
check('allowance: SKILL.md at its entry passes', $exit === 0, $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 30900), $limits => "$skillPath|skill-size|31000\n"]));
check('allowance: SKILL.md below its entry and above the limit passes', $exit === 0, $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 31001), $limits => "$skillPath|skill-size|31000\n"]));
check(
    'allowance: SKILL.md above its entry fails',
    $exit === 1 && str_contains($out, 'SKILL.md is 31001 bytes; the limit is 30720 and bin/lint-plugins-limits.txt allows 31000'),
    $out,
);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', 'Use when testing.', 30720), $limits => "$skillPath|skill-size|31000\n"]));
check(
    'allowance: SKILL.md at or below the limit fails with "remove the entry"',
    $exit === 1 && str_contains($out, sprintf('remove the "%s|skill-size" entry', $skillPath)),
    $out,
);

[$exit, $out] = lint(fixture([$limits => "plugins/demo/skills/gone/SKILL.md|skill-size|31000\n"]));
check('allowance: entry for a missing file fails with "remove the entry"', $exit === 1 && str_contains($out, 'matches no file or plugin — remove the entry'), $out);

[$exit, $out] = lint(fixture([$limits => "$skillPath|size|31000\n"]));
check('allowance: entry with an unknown limit fails', $exit === 1 && str_contains($out, 'line 1 is not "path|limit|size"'), $out);

[$exit, $out] = lint(fixture([$limits => "# comment\n\n$skillPath|size|31000\n"]));
check('allowance: a bad line after an empty line reports its own line number', $exit === 1 && str_contains($out, 'line 3 is not "path|limit|size"'), $out);

[$exit, $out] = lint(fixture(['bin/lint-plugins-allow.txt' => "# comment\n\n$skillPath|run_in_background\n"]));
check('allowlist: a bad line after an empty line reports its own line number', $exit === 1 && str_contains($out, 'line 3 is not "path|token|count"'), $out);

[$exit, $out] = lint(fixture([$skillPath => skill('alpha', str_repeat('d', 250)), $limits => "$skillPath|description|250\n"]));
check('allowance: description at its entry passes', $exit === 0, $out);

[$exit, $out] = lint(fixture([$agentPath => agent('helper', 30500), $limits => "$agentPath|agent-body|30400\n"]));
check('allowance: agent body above its entry fails', $exit === 1 && str_contains($out, 'allows 30400'), $out);

[$exit, $out] = lint(fixture(array_merge($skills(40), [$limits => "plugins/demo|descriptions-total|8026\n"])));
check('allowance: descriptions total at its entry passes', $exit === 0, $out);

// --- --print-allowances ---------------------------------------------------------------
$body = skill('alpha', 'Use when testing.', 31000);
$body = substr($body, 0, -40) . "Use run_in_background here.\n" . filler(12);
[$exit, $out] = lint(fixture([$skillPath => $body]), '--print-allowances');
check(
    '--print-allowances prints the size entry and the token count, and exits 0',
    $exit === 0
        && str_contains($out, "$skillPath|skill-size|31000")
        && str_contains($out, "$skillPath|run_in_background|1"),
    $out,
);

// --- --root= ------------------------------------------------------------------------------
foreach (['' => 'an empty value', $base . '/missing' => 'a missing directory'] as $root => $what) {
    [$exit, $out] = lint($root);
    check(sprintf('--root= with %s exits 2 with a message', $what), $exit === 2 && str_contains($out, '--root= needs an existing directory'), $out);
}

// --- clean up ----------------------------------------------------------------------
exec('rm -rf ' . escapeshellarg($base));

echo sprintf("\n%d checks, %d failed\n", $count, $failures);

exit($failures === 0 ? 0 : 1);

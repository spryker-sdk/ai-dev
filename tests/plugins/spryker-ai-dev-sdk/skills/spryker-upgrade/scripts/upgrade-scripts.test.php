<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts';

/** Zero-dependency tests for the spryker-upgrade scripts. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts/upgrade-scripts.test.php */

require SCRIPT_DIR . '/check-added-comments.php';
require SCRIPT_DIR . '/backoffice-smoke.php';
require SCRIPT_DIR . '/check-tooling-alignment.php';
require SCRIPT_DIR . '/check-baselines.php';
require SCRIPT_DIR . '/check-constant-overrides.php';
require SCRIPT_DIR . '/storage-search-counts.php';
require SCRIPT_DIR . '/check-performance.php';
require SCRIPT_DIR . '/compare-tool-runs.php';
require SCRIPT_DIR . '/run-detectors.php';

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

/**
 * @return array{0: int, 1: string} exit code, combined output
 */
function run_script(string $script, array $args, string $projectDir, string $stateDir, array $env = []): array
{
    $environment = array_merge(getenv(), ['SPRYKER_PROJECT_ROOT' => $projectDir, 'SPRYKER_UPGRADE_STATE_DIR' => $stateDir], $env);
    $process = proc_open(
        array_merge([PHP_BINARY, SCRIPT_DIR . '/' . $script], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $projectDir,
        $environment
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

function git(string $dir, string ...$args): string
{
    $command = 'git -C ' . escapeshellarg($dir) . ' -c user.name=test -c user.email=test@example.com -c commit.gpgsign=false';
    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }

    return trim((string)shell_exec($command . ' 2>&1'));
}

function write_file(string $path, string $contents): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

function fixture(string $path): string
{
    return (string)file_get_contents(__DIR__ . '/fixtures/' . $path);
}

function line_of(string $src, string $needle): int
{
    foreach (explode("\n", $src) as $i => $row) {
        if (str_contains($row, $needle)) {
            return $i + 1;
        }
    }

    return -1;
}

function read_json(string $file): array
{
    return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
}

$tmp = sys_get_temp_dir() . '/upgrade_scripts_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string)realpath($tmp);

// --- check-added-comments: per-file classification ---
$php = <<<'PHP'
<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Pyz\Zed\Foo\Business;

#[\Attribute]
class Foo
{
    /**
     * Specification:
     * - Does a thing.
     * - Does another
     *   thing across lines.
     *
     * @api
     *
     * @param int $a
     *
     * @return int
     */
    public function run(int $a): int
    {
        // explains the next line
        $b = $a + 1; // trailing explanation
        $url = 'http://example.com'; $hash = "#not-a-comment";

        return $b;
    }

    /**
     * {@inheritDoc}
     */
    public function other(): void
    {
    }

    /**
     * upgrade-debt: remove once the vendor fix ships.
     * Temporary shim.
     */
    public function shim(): void
    {
        # hash explanation
        /* block explanation */
        // @phpstan-ignore-next-line
        $x = 1;
    }

    /**
     * Returns the value because of reasons.
     *
     * @return void
     */
    public function summary(): void
    {
    }
}
PHP;
$phpLines = ac_disallowed_comment_lines($php, 'php');
$reportedAt = static fn(string $needle): bool => isset($phpLines[line_of($php, $needle)]);
check('comments php: // explanation reported', $reportedAt('explains the next line'));
check('comments php: trailing comment reported as trailing', ($phpLines[line_of($php, 'trailing explanation')]['kind'] ?? '') === 'trailing');
check('comments php: @param allowed', !$reportedAt('@param int $a'));
check('comments php: @return / @api allowed', !$reportedAt('@return int') && !$reportedAt('@api'));
check('comments php: {@inheritDoc} allowed', !$reportedAt('{@inheritDoc}'));
check('comments php: Specification block allowed (line, bullets, continuation)', !$reportedAt('Specification:') && !$reportedAt('- Does a thing.') && !$reportedAt('thing across lines.'));
check('comments php: upgrade-debt docblock allowed', !$reportedAt('upgrade-debt') && !$reportedAt('Temporary shim.'));
check('comments php: #[Attribute] is not a comment', !$reportedAt('#[\Attribute]'));
check('comments php: # comment reported', $reportedAt('hash explanation'));
check('comments php: /* */ comment reported', $reportedAt('block explanation'));
check('comments php: docblock summary text reported', $reportedAt('Returns the value because of reasons.'));
check('comments php: license header allowed', !$reportedAt('This file is part of'));
check('comments php: a suppression is reported as kind suppression', ($phpLines[line_of($php, '@phpstan-ignore-next-line')]['kind'] ?? '') === 'suppression');
check('comments php: // inside a string is not a comment', !$reportedAt("'http://example.com'"));
check('comments php: exactly the expected lines reported', count($phpLines) === 6);

$js = <<<'JS'
const url = 'http://example.com';
const re = /\/\/not-a-comment/g;
const ratio = total / count; const other = 2 / 1;
// js explanation
let x = 1; /* trailing block */
const tpl = `a // b`;
/**
 * @param {number} a
 */
function f(a) { return a; }
JS;
$jsLines = ac_disallowed_comment_lines($js, 'js');
check('comments js: // explanation reported', isset($jsLines[line_of($js, 'js explanation')]));
check('comments js: trailing block reported as trailing', ($jsLines[line_of($js, 'trailing block')]['kind'] ?? '') === 'trailing');
check('comments js: strings, template literals and regex literals are not comments', count($jsLines) === 2);

$twig = "{# twig explanation #}\n<div>{{ value }}</div> {# trailing twig #}\n{# @var product \\Generated\\Shared\\Transfer\\ProductViewTransfer #}\n<p>{{ 'x' }}</p>\n";
$twigLines = ac_disallowed_comment_lines($twig, 'twig');
check('comments twig: {# #} comment reported', isset($twigLines[1]));
check('comments twig: trailing comment reported as trailing', ($twigLines[2]['kind'] ?? '') === 'trailing');
check('comments twig: @var type hint allowed', !isset($twigLines[3]) && count($twigLines) === 2);

$diff = "diff --git a/src/A.php b/src/A.php\n--- a/src/A.php\n+++ b/src/A.php\n@@ -3,0 +4,2 @@\n+one\n+two\n@@ -10 +12 @@\n-old\n+new\n"
    . "diff --git a/src/B.php b/src/B.php\n--- a/src/B.php\n+++ /dev/null\n@@ -1,2 +0,0 @@\n-x\n-y\n";
check('comments diff: added line numbers parsed, deleted file ignored', ac_parse_added_lines($diff) === ['src/A.php' => [4, 5, 12]]);
check('comments scope: src/Generated, src/Orm and vendor skipped', ac_in_scope('src/Generated/X.php') === null && ac_in_scope('src/Orm/X.php') === null && ac_in_scope('src/Pyz/vendor/x.js') === null);
check('comments scope: src php/js/ts/twig and config php in scope', ac_in_scope('src/Pyz/X.ts') === 'ts' && ac_in_scope('config/Shared/config_default.php') === 'php' && ac_in_scope('config/Shared/x.js') === null);

// --- check-added-comments: CLI against a git fixture ---
$project = $tmp . '/project';
$projectState = $project . '/.spryker-upgrade/state';
write_file($project . '/composer.json', "{}\n");
write_file($project . '/.gitignore', ".spryker-upgrade/\n");
write_file($project . '/src/Pyz/Zed/Foo/Business/Model/Existing.php', "<?php\n\nclass Existing\n{\n    public function a(): int\n    {\n        // pre-existing comment\n        return 1;\n    }\n}\n");
git($project, 'init', '-q');
git($project, 'add', '-A');
git($project, 'commit', '-q', '-m', 'base');
$head = git($project, 'rev-parse', 'HEAD');

[$noBaseCode] = run_script('check-added-comments.php', [], $project, $projectState);
check('comments CLI: no base ref -> exit 2', $noBaseCode === 2);
[$recordCode] = run_script('check-added-comments.php', ['--record-base'], $project, $projectState);
check('comments CLI: --record-base writes HEAD to base-ref', $recordCode === 0 && trim((string)@file_get_contents($projectState . '/base-ref')) === $head);

write_file($project . '/src/Pyz/Zed/Foo/Business/Model/Existing.php', "<?php\n\nclass Existing\n{\n    public function a(): int\n    {\n        // pre-existing comment\n        return 1;\n    }\n\n    public function b(): int\n    {\n        // new explanation\n        return 2;\n    }\n}\n");
write_file($project . '/src/Pyz/Yves/Foo/Theme/default/views/x.twig', "{# twig note #}\n<div></div>\n");
write_file($project . '/src/Generated/Foo.php', "<?php\n// generated note\n");
write_file($project . '/config/Shared/config_default.php', "<?php\n// config note\n");
git($project, 'add', '-A');
git($project, 'commit', '-q', '-m', 'upgrade');
[, $recordAgainOut] = run_script('check-added-comments.php', ['--record-base'], $project, $projectState);
check('comments CLI: second --record-base keeps the existing base', str_contains($recordAgainOut, 'Kept existing') && trim((string)file_get_contents($projectState . '/base-ref')) === $head);
write_file($project . '/src/Pyz/Zed/Foo/Business/Model/Untracked.php', "<?php\n\n// untracked note\nclass Untracked\n{\n}\n");

[$commentsCode, $commentsOut] = run_script('check-added-comments.php', [], $project, $projectState);
$commentsReport = read_json($projectState . '/added-comments-report.json');
$found = array_map(static fn(array $f): string => $f['file'] . ':' . $f['line'], $commentsReport['findings'] ?? []);
check('comments CLI: exit 1 when comments were added', $commentsCode === 1);
check('comments CLI: new explanation reported with file:line', in_array('src/Pyz/Zed/Foo/Business/Model/Existing.php:13', $found, true));
check('comments CLI: pre-existing comment not reported', !in_array('src/Pyz/Zed/Foo/Business/Model/Existing.php:7', $found, true));
check('comments CLI: twig and config comments reported', in_array('src/Pyz/Yves/Foo/Theme/default/views/x.twig:1', $found, true) && in_array('config/Shared/config_default.php:2', $found, true));
check('comments CLI: untracked file reported', in_array('src/Pyz/Zed/Foo/Business/Model/Untracked.php:3', $found, true));
check('comments CLI: src/Generated skipped', !str_contains($commentsOut, 'generated note'));
check('comments CLI: exactly four findings', count($found) === 4);

git($project, 'add', '-A');
git($project, 'commit', '-q', '-m', 'all');
[$cleanCode] = run_script('check-added-comments.php', ['--base', 'HEAD'], $project, $projectState);
check('comments CLI: --base HEAD with nothing added -> exit 0', $cleanCode === 0);
[$badBaseCode] = run_script('check-added-comments.php', ['--base', 'no-such-ref'], $project, $projectState);
check('comments CLI: unknown base ref -> exit 2', $badBaseCode === 2);

// --- check-added-comments: tests/ in scope, pre-existing comments on changed lines ---
check('comments scope: tests php in scope, generated test code skipped', ac_in_scope('tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php') === 'php'
    && ac_in_scope('tests/PyzTest/Zed/Foo/_support/_generated/FooTesterActions.php') === null && ac_in_scope('tests/_output/x.php') === null);
check('comments diff: base path of a renamed file parsed', ac_parse_base_paths("diff --git a/src/Old.php b/src/New.php\n--- a/src/Old.php\n+++ b/src/New.php\n@@ -1 +1 @@\n-a\n+b\n") === ['src/New.php' => 'src/Old.php']);
$acCurrent = [3 => ['text' => 'phpcs:ignore', 'kind' => 'suppression'], 7 => ['text' => 'phpcs:ignore', 'kind' => 'suppression'], 9 => ['text' => 'old note', 'kind' => 'line']];
check('comments: a comment text the base holds once excuses one added line only', array_keys(ac_added_comment_lines($acCurrent, [3, 7], [5 => ['text' => 'phpcs:ignore', 'kind' => 'suppression']])) === [7]);
check('comments: a base comment that an unchanged line keeps excuses no added line', array_keys(ac_added_comment_lines($acCurrent, [3], [5 => ['text' => 'phpcs:ignore', 'kind' => 'suppression']])) === [3]);
$acProject = $tmp . '/project-comments-base';
$acState = $acProject . '/.spryker-upgrade/state';
write_file($acProject . '/composer.json', "{}\n");
write_file($acProject . '/.gitignore', ".spryker-upgrade/\n");
write_file($acProject . '/src/Pyz/Zed/Search/SearchDependencyProvider.php', "<?php\n\nclass SearchDependencyProvider\n{\n    protected function getPlugins(\$container): array // phpcs:ignore\n    {\n        return [];\n    }\n}\n");
write_file($acProject . '/tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php', "<?php\n\nclass FooFacadeTest\n{\n}\n");
git($acProject, 'init', '-q');
git($acProject, 'add', '-A');
git($acProject, 'commit', '-q', '-m', 'base');
run_script('check-added-comments.php', ['--record-base'], $acProject, $acState);
write_file($acProject . '/src/Pyz/Zed/Search/SearchDependencyProvider.php', "<?php\n\nclass SearchDependencyProvider\n{\n    protected function getPlugins(\$container): iterable // phpcs:ignore\n    {\n        return [];\n    }\n\n    protected function getOther(\$container): array // phpcs:ignore\n    {\n        return [];\n    }\n}\n");
write_file($acProject . '/tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php', "<?php\n\nclass FooFacadeTest\n{\n    public function testRead(): void\n    {\n        // arrange the data\n    }\n}\n");
write_file($acProject . '/tests/PyzTest/Zed/Foo/_support/_generated/FooTesterActions.php', "<?php\n// generated note\n");
[$acCode] = run_script('check-added-comments.php', [], $acProject, $acState);
$acFound = array_map(static fn(array $f): string => $f['file'] . ':' . $f['line'], read_json($acState . '/added-comments-report.json')['findings'] ?? []);
check('comments CLI: a pre-existing suppression on a changed line is not reported', !in_array('src/Pyz/Zed/Search/SearchDependencyProvider.php:5', $acFound, true));
check('comments CLI: a new suppression with the same text is reported', in_array('src/Pyz/Zed/Search/SearchDependencyProvider.php:10', $acFound, true));
check('comments CLI: a comment added to a test is reported, generated test code is not', in_array('tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php:7', $acFound, true) && count($acFound) === 2 && $acCode === 1);

// --- twig-shadow-map: ported, resolved and skipped files ---
$tsm = $tmp . '/twig-shadow';
$tsmState = $tsm . '/.state';
$tsmYvesVendor = $tsm . '/vendor/spryker-shop/shop-ui/src/SprykerShop/Yves/ShopUi/Theme/default/components/molecules';
$tsmYvesProject = $tsm . '/src/Pyz/Yves/ShopUi/Theme/default/components/molecules';
$tsmZedVendor = $tsm . '/vendor/spryker/gui/src/Spryker/Zed/Gui/Presentation/Layout/layout.twig';
$tsmZedProject = $tsm . '/src/Pyz/Zed/Gui/Presentation/Layout/layout.twig';
write_file($tsm . '/composer.json', "{}\n");
write_file($tsmYvesVendor . '/a/a.twig', "<div class=\"a\">\n    <span>\n    {{ title }}\n</div>\n");
write_file($tsmYvesProject . '/a/a.twig', "<div class=\"a project\">\n    <span>\n    {{ title }}\n</div>\n");
write_file($tsmYvesVendor . '/b/b.twig', "<div class=\"b\">\n    {{ title }}\n</div>\n");
write_file($tsmYvesProject . '/b/b.twig', "<div class=\"b project\">\n    {{ title }}\n</div>\n");
write_file($tsmZedVendor, "<main>\n    {% block content %}{% endblock %}\n</main>\n");
write_file($tsmZedProject, "<main class=\"project\">\n    {% block content %}{% endblock %}\n</main>\n");
[$tsmSnapCode] = run_script('twig-shadow-map.php', ['snapshot'], $tsm, $tsmState);
write_file($tsmYvesVendor . '/a/a.twig', "<div class=\"a\">\n    <span>\n    {{ title | trans }}\n</div>\n");
write_file($tsmYvesProject . '/a/a.twig', "<div class=\"a project\">\n    <span>\n    {{ title | trans }}\n</div>\n");
write_file($tsmYvesVendor . '/b/b.twig', "<div class=\"b\">\n    {{ title | trans }}\n</div>\n");
write_file($tsmZedVendor, "<main>\n    {% block content %}{% endblock %}\n    {% block footer %}{% endblock %}\n</main>\n");
[$tsmCode, $tsmOut] = run_script('twig-shadow-map.php', ['diff'], $tsm, $tsmState);
check('twig-shadow-map: a project file that holds the vendor change is PORTED, the others stay conflicts', $tsmSnapCode === 0 && $tsmCode === 1
    && str_contains($tsmOut, 'VENDOR_FILE_CHANGED 2') && str_contains($tsmOut, 'PORTED 1') && !str_contains($tsmOut, 'molecules/a/a.twig vendor'));
[$tsmUnknownCode] = run_script('twig-shadow-map.php', ['resolve', 'src/Pyz/Zed/Gui/Presentation/Layout/none.twig', '--reason', 'x'], $tsm, $tsmState);
[$tsmNoReasonCode] = run_script('twig-shadow-map.php', ['resolve', 'src/Pyz/Zed/Gui/Presentation/Layout/layout.twig'], $tsm, $tsmState);
check('twig-shadow-map: resolve of a file not in the snapshot or without a reason -> exit 2', $tsmUnknownCode === 2 && $tsmNoReasonCode === 2);
run_script('twig-shadow-map.php', ['resolve', 'src/Pyz/Zed/Gui/Presentation/Layout/layout.twig', '--reason', 'footer block added by hand'], $tsm, $tsmState);
[$tsmBadAppCode] = run_script('twig-shadow-map.php', ['skip-app', 'Glue', '--reason', 'x'], $tsm, $tsmState);
run_script('twig-shadow-map.php', ['skip-app', 'Yves', '--reason', 'the project runs no storefront'], $tsm, $tsmState);
[$tsmSettledCode, $tsmSettledOut] = run_script('twig-shadow-map.php', ['diff'], $tsm, $tsmState);
check('twig-shadow-map: a resolved file and a skipped application leave no conflict -> exit 0', $tsmBadAppCode === 2 && $tsmSettledCode === 0
    && str_contains($tsmSettledOut, 'RESOLVED 1') && str_contains($tsmSettledOut, 'SKIPPED 2') && str_contains($tsmSettledOut, 'Skipped applications (skip-app): Yves'));
write_file($tsmZedVendor, "<main>\n    {% block content %}{% endblock %}\n    {% block footer %}{% endblock %}\n    {% block scripts %}{% endblock %}\n</main>\n");
[$tsmReopenCode] = run_script('twig-shadow-map.php', ['diff'], $tsm, $tsmState);
check('twig-shadow-map: a resolved file whose vendor file changed again is a conflict again', $tsmReopenCode === 1);

// --- check-tooling-alignment ---
$yaml = "version: '0.1'\nimage:\n    tag: spryker/php:8.3 # pinned\n    environment:\n        SPRYKER_X: 1\nservices:\n    database:\n        engine: postgres\n        version: '17'\n    search:\n        engine: opensearch\n        version: 2.x\n";
$scalars = ta_yaml_scalars($yaml);
check('tooling yaml: nested scalars by dotted path, quotes and comments stripped', ($scalars['image.tag'] ?? '') === 'spryker/php:8.3' && ($scalars['services.database.version'] ?? '') === '17' && ($scalars['image.environment.SPRYKER_X'] ?? '') === '1');

$reference = $tmp . '/reference';
write_file($reference . '/composer.json', json_encode(['require' => ['spryker/kernel' => '^3.0'], 'require-dev' => [
    'phpstan/phpstan' => '^2.1', 'spryker-sdk/evaluator' => '^1.0', 'codeception/codeception' => '^5.0', 'spryker/code-sniffer' => '^0.17',
    'spryker-sdk/spryk' => '^0.5',
]]));
write_file($reference . '/.git.docker', "1.66.0\n");
write_file($reference . '/deploy.dev.yml', $yaml);
write_file($reference . '/deploy.ci.yml', "image:\n    tag: spryker/php:8.3\n");

$tooling = $tmp . '/tooling';
$toolingState = $tooling . '/.state';
write_file($tooling . '/composer.json', json_encode(['require' => ['spryker/kernel' => '^3.0'], 'require-dev' => [
    'phpstan/phpstan' => '^1.10', 'spryker-sdk/evaluator' => '^1.0', 'spryker/code-sniffer' => '^0.17', 'phpstan/phpstan-deprecation-rules' => '^1.0',
    'spryker-sdk/spryk' => '^0.4',
]]));
mkdir($tooling . '/src/Pyz', 0777, true);
write_file($tooling . '/.git.docker', "1.50.0\n");
write_file($tooling . '/deploy.dev.yml', str_replace(['php:8.3', 'postgres'], ['php:8.2', 'mysql'], $yaml));

[$toolCode, $toolOut] = run_script('check-tooling-alignment.php', ['--reference', $reference], $tooling, $toolingState);
$toolReport = read_json($toolingState . '/tooling-alignment-report.json');
$toolRows = [];
foreach ($toolReport['rows'] ?? [] as $r) {
    $toolRows[$r['item']] = $r['status'];
}
check('tooling: exit 1 when tooling differs', $toolCode === 1);
check('tooling: phpstan constraint difference detected', ($toolRows['phpstan/phpstan'] ?? '') === 'differs');
check('tooling: same evaluator constraint is ok', ($toolRows['spryker-sdk/evaluator'] ?? '') === 'same');
check('tooling: package missing in project detected', ($toolRows['codeception/codeception'] ?? '') === 'missing-in-project');
check('tooling: project-only package is informational', ($toolRows['phpstan/phpstan-deprecation-rules'] ?? '') === 'project-only');
check('tooling: non-tooling packages ignored', !isset($toolRows['spryker/kernel']));
check('tooling: spryker-sdk packages outside the tooling set ignored', !isset($toolRows['spryker-sdk/spryk']));
check('tooling: missing-in-project and project-only rows are not failures', !ta_is_failing(['group' => 'composer', 'item' => 'x', 'project' => null, 'reference' => '^1', 'status' => 'missing-in-project']) && !ta_is_failing(['group' => 'composer', 'item' => 'x', 'project' => '^1', 'reference' => null, 'status' => 'project-only']));
check('tooling: a .git.docker missing in the project is a failure', ta_is_failing(['group' => 'docker-sdk', 'item' => '.git.docker', 'project' => null, 'reference' => '1.66.0', 'status' => 'missing-in-project']));
check('tooling: .git.docker pin difference detected', ($toolRows['.git.docker'] ?? '') === 'differs');
check('tooling: deploy image tag and database engine differences detected', ($toolRows['deploy.dev.yml image.tag'] ?? '') === 'differs' && ($toolRows['deploy.dev.yml services.database.engine'] ?? '') === 'differs');
check('tooling: equal deploy service version is ok', ($toolRows['deploy.dev.yml services.search.version'] ?? '') === 'same');
check('tooling: deploy file only in reference is not compared', !isset($toolRows['deploy.ci.yml image.tag']));
check('tooling: table printed', str_contains($toolOut, 'phpstan/phpstan') && str_contains($toolOut, '^2.1'));

$aligned = json_decode((string)file_get_contents($reference . '/composer.json'), true);
$aligned['require-dev']['phpstan/phpstan-deprecation-rules'] = '^1.0';
unset($aligned['require-dev']['codeception/codeception']);
write_file($tooling . '/composer.json', json_encode($aligned));
copy($reference . '/.git.docker', $tooling . '/.git.docker');
copy($reference . '/deploy.dev.yml', $tooling . '/deploy.dev.yml');
[$alignedCode] = run_script('check-tooling-alignment.php', ['--reference', $reference], $tooling, $toolingState);
check('tooling: exit 0 when aligned (project-only and missing-in-project packages allowed)', $alignedCode === 0);
[$noRefCode] = run_script('check-tooling-alignment.php', [], $tooling, $toolingState);
check('tooling: missing --reference -> exit 2', $noRefCode === 2);

// --- check-tooling-alignment: Docker SDK pins, deploy files, frontend, moved packages ---
$sdkOrigin = $tmp . '/docker-sdk-origin';
write_file($sdkOrigin . '/sdk', "1\n");
git($sdkOrigin, 'init', '-q');
git($sdkOrigin, 'add', '-A');
git($sdkOrigin, 'commit', '-q', '-m', 'one');
git($sdkOrigin, 'tag', '-a', '1.66.0', '-m', 'release');
$sdkHashA = git($sdkOrigin, 'rev-parse', 'HEAD');
write_file($sdkOrigin . '/sdk', "2\n");
git($sdkOrigin, 'commit', '-q', '-am', 'two');
git($sdkOrigin, 'tag', '1.70.0');
$sdkHashB = git($sdkOrigin, 'rev-parse', 'HEAD');
$pins = $tmp . '/pins';
write_file($pins . '/composer.json', "{}\n");
mkdir($pins . '/src/Pyz', 0777, true);
git($tmp, 'clone', '-q', $sdkOrigin, $pins . '/docker');
git($pins . '/docker', 'checkout', '-q', $sdkHashA);
check('tooling pins: a commit hash and the tag of that commit are the same (docker/ checkout)', ta_pin_status($pins, $sdkHashA, '1.66.0') === 'same');
check('tooling pins: a short hash of another commit differs from the tag', ta_pin_status($pins, substr($sdkHashB, 0, 7), '1.66.0') === 'differs');
git($pins . '/docker', 'tag', '-d', '1.70.0');
check('tooling pins: a tag missing in docker/ resolves with git ls-remote on its origin', ta_pin_status($pins, $sdkHashB, '1.70.0') === 'same');
git($pins . '/docker', 'remote', 'set-url', 'origin', $tmp . '/no-such-remote');
check('tooling pins: a tag that resolves nowhere -> unknown, and unknown fails', ta_pin_status($pins, $sdkHashB, '1.70.0') === 'unknown' && ta_is_failing(['group' => 'docker-sdk', 'item' => '.git.docker', 'project' => $sdkHashB, 'reference' => '1.70.0', 'status' => 'unknown']));
git($pins . '/docker', 'remote', 'set-url', 'origin', $sdkOrigin);
check('tooling pins: a hash and its prefix are the same, two tag names differ', ta_pin_status($pins, $sdkHashA, substr($sdkHashA, 0, 7)) === 'same' && ta_pin_status($pins, '1.66.0', '1.70.0') === 'differs');

[$noPinCode, $noPinOut] = run_script('check-tooling-alignment.php', ['--docker-checkout'], $pins, $pins . '/.state');
check('tooling --docker-checkout: nothing pinned -> OK, exit 0', $noPinCode === 0 && str_contains($noPinOut, 'nothing is pinned'));
write_file($pins . '/.git.docker', "1.66.0\n");
[$atPinCode, $atPinOut] = run_script('check-tooling-alignment.php', ['--docker-checkout'], $pins, $pins . '/.state');
check('tooling --docker-checkout: docker/ at the pinned tag -> OK, exit 0', $atPinCode === 0 && str_contains($atPinOut, '--docker-checkout: OK docker/ is at'));
git($pins . '/docker', 'checkout', '-q', $sdkHashB);
[$offPinCode, $offPinOut] = run_script('check-tooling-alignment.php', ['--docker-checkout'], $pins, $pins . '/.state');
check('tooling --docker-checkout: docker/ at another commit -> FOUND with the checkout command, exit 1', $offPinCode === 1 && str_contains($offPinOut, '--docker-checkout: FOUND docker/ is at') && str_contains($offPinOut, 'git -C docker checkout 1.66.0'));
$noDocker = $tmp . '/no-docker';
write_file($noDocker . '/composer.json', "{}\n");
write_file($noDocker . '/.git.docker', "1.66.0\n");
mkdir($noDocker . '/src/Pyz', 0777, true);
[$noDockerCode, $noDockerOut] = run_script('check-tooling-alignment.php', ['--docker-checkout'], $noDocker, $noDocker . '/.state');
check('tooling --docker-checkout: no docker/ checkout -> FOUND with the clone command, exit 1', $noDockerCode === 1 && str_contains($noDockerOut, 'docker/ is not checked out') && str_contains($noDockerOut, 'git clone '));
write_file($noDocker . '/.git.docker', "1.66.0; touch pwned\n");
[$badPinCode, $badPinOut] = run_script('check-tooling-alignment.php', ['--docker-checkout'], $noDocker, $noDocker . '/.state');
check('tooling --docker-checkout: a pin with other characters -> FOUND, no command, exit 1', $badPinCode === 1 && str_contains($badPinOut, 'not a tag or commit name') && !str_contains($badPinOut, 'touch pwned') && !str_contains($badPinOut, 'git '));

$deployRef = $tmp . '/deploy-reference';
write_file($deployRef . '/composer.json', "{}\n");
write_file($deployRef . '/package.json', json_encode(['engines' => ['node' => '>=24.0.0', 'npm' => '>=10.0.0']]));
write_file($deployRef . '/deploy.dev.yml', "image:\n    tag: spryker/php:8.5\n    node:\n        version: 24\n        npm: 10\nservices:\n    database:\n        engine: mysql\n");
write_file($deployRef . '/deploy.prod.yml', "image:\n    tag: spryker/php:8.5\nservices:\n    database:\n        engine: postgres\n");
$deploys = $tmp . '/deploys';
write_file($deploys . '/composer.json', "{}\n");
mkdir($deploys . '/src/Pyz', 0777, true);
write_file($deploys . '/package.json', json_encode(['engines' => ['node' => '>=18.0.0', 'npm' => '>=10.0.0']]));
copy($deployRef . '/deploy.dev.yml', $deploys . '/deploy.dev.yml');
write_file($deploys . '/deploy.ci.yml', "image:\n    tag: spryker/php:8.4\n    node:\n        version: 18\nservices:\n    database:\n        engine: mysql\n");
write_file($deploys . '/deploy.local.yml', "image:\n    tag: spryker/php:8.3\n");
write_file($deploys . '/.gitignore', "/deploy.local.yml\n");
git($deploys, 'init', '-q');
[$deploysCode, $deploysOut] = run_script('check-tooling-alignment.php', ['--reference', $deployRef], $deploys, $deploys . '/.state');
$deployRows = [];
foreach (read_json($deploys . '/.state/tooling-alignment-report.json')['rows'] ?? [] as $r) {
    $deployRows[$r['item']] = $r['status'];
}
check('tooling deploy: a deploy file the reference lacks is compared with the shared reference values', $deploysCode === 1 && ($deployRows['deploy.ci.yml image.tag *'] ?? '') === 'differs' && ($deployRows['deploy.ci.yml image.node.version *'] ?? '') === 'differs');
check('tooling deploy: a key the reference deploy files disagree on -> not-compared, informational', ($deployRows['deploy.ci.yml services.database.engine'] ?? '') === 'not-compared' && !ta_is_failing(['group' => 'deploy', 'item' => 'x', 'project' => 'mysql', 'reference' => null, 'status' => 'not-compared']) && str_contains($deploysOut, 'NOT-COMPARED'));
check('tooling deploy: a gitignored deploy file is not compared and is named', array_filter(array_keys($deployRows), static fn(string $item): bool => str_starts_with($item, 'deploy.local.yml')) === [] && str_contains($deploysOut, 'ignored by git: deploy.local.yml'));
check('tooling deploy: Node in the deploy file and package.json engines are compared', ($deployRows['deploy.dev.yml image.node.version'] ?? '') === 'same' && ($deployRows['package.json engines.node'] ?? '') === 'differs' && ($deployRows['package.json engines.npm'] ?? '') === 'same');
check('tooling deploy: ok rows are counted, not listed', str_contains($deploysOut, 'row(s) ok, not listed') && !str_contains($deploysOut, 'deploy.dev.yml image.tag'));
check('tooling: behat/gherkin and spryker/testify belong to the tooling set', array_keys(ta_tooling_packages(['require-dev' => ['behat/gherkin' => '^4.18', 'spryker/testify' => '^3.67', 'spryker/kernel' => '^3.0']])) === ['behat/gherkin', 'spryker/testify']);

$lockOfMoved = static fn(array $packages): string => json_encode(['packages' => array_map(
    static fn(string $name, array $p): array => ['name' => $name, 'version' => $p[0], 'require' => array_fill_keys($p[1], '*')],
    array_keys($packages),
    array_values($packages)
)]);
$moved = $tmp . '/moved';
write_file($moved . '/composer.json', json_encode(['require' => ['php' => '>=8.3', 'spryker/kernel' => '^3.0'], 'require-dev' => ['phpunit/phpunit' => '^12.0']]));
mkdir($moved . '/src/Pyz', 0777, true);
write_file($moved . '/before.lock', $lockOfMoved(['spryker/kernel' => ['3.80.0', ['symfony/uid', 'psr/log']], 'symfony/uid' => ['v6.4.0', []], 'psr/log' => ['3.0.0', []], 'phpunit/phpunit' => ['11.5.0', ['sebastian/diff']], 'sebastian/diff' => ['6.0.0', []]]));
write_file($moved . '/composer.lock', $lockOfMoved(['spryker/kernel' => ['3.80.0', ['symfony/uid', 'psr/log']], 'symfony/uid' => ['v7.4.0', []], 'psr/log' => ['3.0.2', []], 'phpunit/phpunit' => ['12.5.0', ['sebastian/diff']], 'sebastian/diff' => ['7.0.0', []]]));
[$movedCode, $movedOut] = run_script('check-tooling-alignment.php', ['--moved-since', $moved . '/before.lock'], $moved, $moved . '/.state');
check('tooling --moved-since: a runtime package across a major -> FOUND, exit 1; a tool dependency is not a runtime major', $movedCode === 1 && str_contains($movedOut, 'FOUND runtime majors 1, runtime minor/patch 1, tool dependencies 1') && str_contains($movedOut, 'MAJOR symfony/uid v6.4.0 -> v7.4.0') && !str_contains($movedOut, 'MAJOR sebastian/diff'));
write_file($moved . '/composer.lock', $lockOfMoved(['spryker/kernel' => ['3.80.0', ['symfony/uid', 'psr/log']], 'symfony/uid' => ['v6.4.0', []], 'psr/log' => ['3.0.0', []], 'phpunit/phpunit' => ['12.5.0', ['sebastian/diff']], 'sebastian/diff' => ['7.0.0', []]]));
[$toolsOnlyCode, $toolsOnlyOut] = run_script('check-tooling-alignment.php', ['--moved-since', $moved . '/before.lock'], $moved, $moved . '/.state');
check('tooling --moved-since: only the tools and their own dependencies moved -> OK, exit 0', $toolsOnlyCode === 0 && str_contains($toolsOnlyOut, 'OK runtime majors 0, runtime minor/patch 0, tool dependencies 1'));

// --- check-baselines ---
$baselineState = $tmp . '/baseline-state';
[$blCode, $blOut] = run_script('check-baselines.php', [], $tooling, $baselineState);
$allNames = ['base-ref', 'codecept-baseline.txt', 'phpstan-baseline-run.txt', 'sniff-baseline.txt', 'evaluator-baseline.txt', 'backoffice-smoke-baseline.json', 'api-smoke-baseline.json', 'constant-overrides-baseline.json', 'plugin-usage-baseline.json', 'config-constants-baseline.json', 'typed-members-baseline.json', 'storage-search-counts-before.json'];
check('baselines: exit 1 with an empty state dir', $blCode === 1);
check('baselines: every missing file named', array_filter($allNames, static fn(string $n): bool => !str_contains($blOut, $n)) === []);
check('baselines: a missing API baseline is named with the api-smoke command', preg_match('/MISSING\s+api-smoke-baseline\.json\s+php \$UP\/api-smoke\.php --baseline/', $blOut) === 1);
$realResults = [
    'base-ref' => "0123456789abcdef0123456789abcdef01234567\n",
    'codecept-baseline.txt' => "Codeception PHP Testing Framework\n\e[32mFAILURES!\e[0m\r\nTests: 10, Assertions: 20, Failures: 1.\r\n",
    'phpstan-baseline-run.txt' => " 3/3 [============================] 100%\n\n [ERROR] Found 3 errors\n",
    'sniff-baseline.txt' => "Run Code Style Sniffer for PROJECT\n",
    'evaluator-baseline.txt' => "====================\nPHP_VERSION_CHECKER\n====================\nRead more: https://docs.spryker.com\n",
    'api-smoke-baseline.json' => json_encode(['results' => []]) . "\n",
    'constant-overrides-baseline.json' => json_encode(['overrides' => []]) . "\n",
    'plugin-usage-baseline.json' => json_encode(['missing' => [], 'deprecated' => []]) . "\n",
    'config-constants-baseline.json' => json_encode(['problems' => []]) . "\n",
    'typed-members-baseline.json' => json_encode(['problems' => []]) . "\n",
    'storage-search-counts-before.json' => json_encode(['tables' => ['spy_product_abstract_storage' => 3], 'totalRows' => 3]) . "\n",
];
foreach ($realResults as $name => $contents) {
    file_put_contents($baselineState . '/' . $name, $contents);
}
[$blMissingBo] = run_script('check-baselines.php', [], $tooling, $baselineState);
[$blNoBo] = run_script('check-baselines.php', ['--no-backoffice'], $tooling, $baselineState);
check('baselines: Back Office baseline required by default', $blMissingBo === 1);
check('baselines: --no-backoffice makes it optional', $blNoBo === 0);
file_put_contents($baselineState . '/backoffice-smoke-baseline.json', "{}\n");
[$blBoEmpty, $blBoEmptyOut] = run_script('check-baselines.php', [], $tooling, $baselineState);
check('baselines: Back Office baseline without results -> exit 1, NO RESULT', $blBoEmpty === 1 && str_contains($blBoEmptyOut, 'NO RESULT'));
file_put_contents($baselineState . '/backoffice-smoke-baseline.json', json_encode(['results' => []]) . "\n");
[$blAll] = run_script('check-baselines.php', [], $tooling, $baselineState);
check('baselines: exit 0 when all present with a result', $blAll === 0);
check('baselines: bl_status lists the twelve files', array_keys(bl_status($baselineState, true)) === $allNames);
rename($baselineState . '/api-smoke-baseline.json', $baselineState . '/api.bak');
[$blNoApiFile] = run_script('check-baselines.php', [], $tooling, $baselineState);
[$blNoApi, $blNoApiOut] = run_script('check-baselines.php', ['--no-api'], $tooling, $baselineState);
check('baselines: the API baseline is required by default; --no-api makes it optional and says the API check is not done', $blNoApiFile === 1 && $blNoApi === 0 && str_contains($blNoApiOut, 'api-smoke.php'));
rename($baselineState . '/api.bak', $baselineState . '/api-smoke-baseline.json');
check('baselines content: an API baseline without a "results" list or a "notApplicable" reason fails', bl_content_problem('api-smoke-baseline.json', "{}\n") !== null && bl_content_problem('api-smoke-baseline.json', json_encode(['notApplicable' => '']) . "\n") !== null);
file_put_contents($baselineState . '/api-smoke-baseline.json', json_encode(['notApplicable' => 'deploy.dev.yml names no Glue application']) . "\n");
[$blApiNa, $blApiNaOut] = run_script('check-baselines.php', [], $tooling, $baselineState);
check('baselines: a not-applicable API baseline passes and its reason is printed', $blApiNa === 0 && preg_match('/ok\s+api-smoke-baseline\.json\s+not applicable: deploy\.dev\.yml names no Glue application/', $blApiNaOut) === 1);
file_put_contents($baselineState . '/api-smoke-baseline.json', json_encode(['results' => []]) . "\n");
check('baselines content: a detector baseline without its finding list fails', bl_content_problem('plugin-usage-baseline.json', "{}\n") !== null && bl_content_problem('typed-members-baseline.json', json_encode(['problems' => []])) === null);
$pickFrom = [];
foreach (['A', 'A', 'A', 'A', 'B', 'C', 'C'] as $index => $category) {
    $pickFrom[] = spryker_upgrade_finding($category, 'finding ' . $index);
}
check('detector output: the limit keeps one finding of each category, then fills in order', array_map(static fn (array $f): string => $f['text'], spryker_upgrade_pick_findings($pickFrom, 4)) === ['finding 0', 'finding 1', 'finding 4', 'finding 5']);
check('detector output: a limit below the number of categories keeps the first categories; 0 keeps none', array_map(static fn (array $f): string => $f['category'], spryker_upgrade_pick_findings($pickFrom, 2)) === ['A', 'B'] && spryker_upgrade_pick_findings($pickFrom, 0) === []);
$noteState = $tmp . '/note-state';
mkdir($noteState, 0777, true);
check('detector output: findings without a Phase 0 result -> a note that names the file', str_contains((string)spryker_upgrade_baseline_note($noteState, 'plugin-usage', false, true), 'plugin-usage-baseline.json'));
file_put_contents($noteState . '/plugin-usage-baseline.json', "{}\n");
check('detector output: no note with a Phase 0 result, in the Phase 0 run, or without findings', spryker_upgrade_baseline_note($noteState, 'plugin-usage', false, true) === null && spryker_upgrade_baseline_note($noteState, 'typed-members', true, true) === null && spryker_upgrade_baseline_note($noteState, 'typed-members', false, false) === null);
check('baselines: --no-data leaves out the storage/search counts baseline', !in_array('storage-search-counts-before.json', array_keys(bl_status($baselineState, true, false)), true));
check('baselines content: a counts snapshot without rows fails', str_starts_with((string)bl_content_problem('storage-search-counts-before.json', json_encode(['tables' => ['a_storage' => 0], 'totalRows' => 0])), 'no rows'));
check('baselines content: a constant-overrides file without overrides list fails', bl_content_problem('constant-overrides-baseline.json', "{}\n") !== null);
rename($baselineState . '/storage-search-counts-before.json', $baselineState . '/counts.bak');
[$blNoCounts] = run_script('check-baselines.php', [], $tooling, $baselineState);
[$blNoData, $blNoDataOut] = run_script('check-baselines.php', ['--no-data'], $tooling, $baselineState);
check('baselines: counts baseline required by default', $blNoCounts === 1);
check('baselines: --no-data makes it optional and says the publish check is not done', $blNoData === 0 && str_contains($blNoDataOut, 'publish check'));
rename($baselineState . '/counts.bak', $baselineState . '/storage-search-counts-before.json');

check('baselines content: empty file fails', bl_content_problem('sniff-baseline.txt', " \n\r\n") === 'empty');
check('baselines content: codecept OK summary accepted', bl_content_problem('codecept-baseline.txt', "OK (12 tests, 30 assertions)\n") === null);
check('baselines content: codecept without a summary fails', bl_content_problem('codecept-baseline.txt', "Service 'testing' is not running\n") !== null);
check('baselines content: phpstan [OK] accepted', bl_content_problem('phpstan-baseline-run.txt', " [OK] No errors\n") === null);
check('baselines content: phpstan without a result line fails', bl_content_problem('phpstan-baseline-run.txt', "Invalid configuration:\nUnexpected item 'parameters › foo'.\n") !== null);
check('baselines content: sniffer command error fails', str_contains((string)bl_content_problem('sniff-baseline.txt', "\n  Command \"code:sniff:style\" is not defined.  \n\n"), 'is not defined'));
check('baselines content: sniffer violations accepted', bl_content_problem('sniff-baseline.txt', "FILE: src/Pyz/X.php\nFOUND 2 ERRORS AFFECTING 2 LINES\n") === null);
check('baselines content: evaluator usage error fails', bl_content_problem('evaluator-baseline.txt', "Could not open input file: vendor/bin/evaluator\n") !== null);
check('baselines content: evaluator Success! accepted', bl_content_problem('evaluator-baseline.txt', "\e[42mSuccess!\e[0m\n") === null);
check('baselines content: base-ref must be a commit hash', bl_content_problem('base-ref', "HEAD\n") !== null);

file_put_contents($baselineState . '/phpstan-post-tooling.txt', "Error response from daemon: container is not running\n");
[$blPostBad, $blPostBadOut] = run_script('check-baselines.php', [], $tooling, $baselineState);
check('baselines: a post-tooling re-take without a result -> exit 1, file named', $blPostBad === 1 && str_contains($blPostBadOut, 'phpstan-post-tooling.txt'));
check('baselines: an existing post-tooling re-take is listed after the required files', array_keys(bl_status($baselineState, true)) === array_merge($allNames, ['phpstan-post-tooling.txt']));
file_put_contents($baselineState . '/phpstan-post-tooling.txt', " [ERROR] Found 3 errors\n");
[$blPostOk] = run_script('check-baselines.php', [], $tooling, $baselineState);
check('baselines: a post-tooling re-take with a result -> exit 0', $blPostOk === 0);
[$blBadArg] = run_script('check-baselines.php', ['--bogus'], $tooling, $baselineState);
check('baselines: unknown argument -> exit 2', $blBadArg === 2);

// --- backoffice-smoke: parsing functions ---
$loginHtml = <<<'HTML'
<html><body>
<form name="auth" method="post" action="/security-gui/login_check">
  <input type="text" id="auth_username" name="auth[username]" required>
  <input type="password" id="auth_password" name="auth[password]">
  <input type="hidden" id="auth__token" name="auth[_token]" value="abc123">
  <button type="submit">Login</button>
</form>
</body></html>
HTML;
$form = bo_parse_login_form($loginHtml, 'http://bo.local/security-gui/login');
check('smoke: CSRF token extracted', bo_extract_csrf($loginHtml) === ['name' => 'auth[_token]', 'value' => 'abc123']);
check('smoke: login form fields and action resolved', ($form['userField'] ?? '') === 'auth[username]' && ($form['passwordField'] ?? '') === 'auth[password]' && ($form['action'] ?? '') === 'http://bo.local/security-gui/login_check');
check('smoke: no CSRF field -> null', bo_extract_csrf('<form><input type="text" name="u"><input type="password" name="p"></form>') === null);

$dashboardHtml = <<<'HTML'
<html><body>
<nav class="navbar-default navbar-static-side"><ul id="side-menu">
  <li><a href="/sales">Sales</a></li>
  <li><a href="#">Catalog</a><ul><li><a href="/product-management">Products</a></li></ul></li>
  <li><a href="/security-gui/logout">Logout</a></li>
  <li><a href="http://other.host/x">External</a></li>
  <li><a href="/customer/delete?id-customer=1">Delete</a></li>
  <li><a href="javascript:void(0)">JS</a></li>
  <li><a href="/sales">Sales again</a></li>
</ul></nav>
<main><a href="/not-in-nav">Content link</a></main>
</body></html>
HTML;
check('smoke: nav links are same-origin, deduplicated, without logout/destructive/js links', bo_extract_nav_links($dashboardHtml, 'http://bo.local/') === ['http://bo.local/sales', 'http://bo.local/product-management']);
check('smoke: no nav container -> all same-origin links', bo_extract_nav_links('<div><a href="/a">A</a><a href="b">B</a><a href="https://x.io/">X</a></div>', 'http://bo.local/dir/page') === ['http://bo.local/a', 'http://bo.local/dir/b']);
check('smoke: destructive paths and queries skipped', bo_is_destructive('http://bo.local/sales/cancel') && bo_is_destructive('http://bo.local/x?action=remove') && bo_is_destructive('http://bo.local/user/deactivate?id=1'));
check('smoke: read-only page is not destructive', !bo_is_destructive('http://bo.local/sales/detail?id-sales-order=1'));

$tablesHtml = '<table class="table gui-table-data" data-ajax="/sales/index/table?x=1&amp;y=2"></table>'
    . '<table data-url="/customer/index/table"></table><table data-ajax="/sales/index/table?x=1&amp;y=2"></table><table></table>';
check('smoke: table data-ajax/data-url endpoints extracted, entities decoded, deduplicated', bo_extract_table_endpoints($tablesHtml, 'http://bo.local/sales') === ['http://bo.local/sales/index/table?x=1&y=2', 'http://bo.local/customer/index/table']);

check('smoke: Whoops page detected', bo_detect_exception('<div class="Whoops container">x</div>') === 'Whoops');
check('smoke: Stack trace / Fatal error / Uncaught detected', bo_detect_exception('<pre>Stack trace: #0</pre>') !== null && bo_detect_exception('Fatal error: x') !== null && bo_detect_exception('Uncaught TypeError') !== null);
check('smoke: Exception in title detected', str_contains((string)bo_detect_exception('<title>Symfony\Component\HttpKernel\Exception\NotFoundHttpException</title>'), 'NotFoundHttpException'));
check('smoke: Exception outside title/h1 is not flagged', bo_detect_exception('<title>Sales</title><p>Exception list</p>') === null);

$ok = ['status' => 200, 'url' => 'http://bo.local/sales/index/table', 'body' => '{"data":[]}', 'contentType' => 'application/json', 'error' => null];
check('smoke: JSON table response is a success', bo_problem($ok, 'table', '/security-gui/login') === null);
check('smoke: HTML table response is a problem', str_starts_with((string)bo_problem(['body' => '<html>Whoops</html>'] + $ok, 'table', '/security-gui/login'), 'not JSON'));
check('smoke: 500 page is a problem', bo_problem(['status' => 500, 'body' => ''] + $ok, 'page', '/security-gui/login') === 'HTTP 500');
check('smoke: redirect back to login is a problem', bo_problem(['url' => 'http://bo.local/security-gui/login', 'body' => '<html></html>'] + $ok, 'page', '/security-gui/login') === 'redirected to login');
check('smoke: relative href resolved against the page directory', bo_resolve_url('index/table', 'http://bo.local/sales/list') === 'http://bo.local/sales/index/table');

[$smokeNoUrl] = run_script('backoffice-smoke.php', [], $tooling, $toolingState);
check('smoke CLI: missing --url -> exit 2', $smokeNoUrl === 2);
[$smokeNoCreds, $smokeNoCredsOut] = run_script('backoffice-smoke.php', ['--url', 'http://bo.local'], $tooling, $toolingState, ['SPRYKER_BACKOFFICE_USER' => '', 'SPRYKER_BACKOFFICE_PASSWORD' => '']);
check('smoke CLI: missing credentials -> exit 2', $smokeNoCreds === 2 && str_contains($smokeNoCredsOut, 'SPRYKER_BACKOFFICE_PASSWORD'));

$smokeDir = $tmp . '/smoke';
$smokeState = $smokeDir . '/.state';
write_file($smokeDir . '/composer.json', "{}\n");
write_file($smokeDir . '/router.php', <<<'PHP'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$scenario = explode('/', trim($path, '/'))[0] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents(__DIR__ . '/posts.log', $path . ' ' . http_build_query($_POST) . "\n", FILE_APPEND);
}
$action = $scenario === 'foreignform' ? 'http://localhost:' . $_SERVER['SERVER_PORT'] . '/foreignform/login_check' : '/' . $scenario . '/login_check';
$form = '<form method="post" action="' . $action . '"><input type="text" name="u"><input type="password" name="p"><input type="hidden" name="_token" value="t"></form>';
if ($scenario === 'steal' && $path === '/steal/login_check') {
    header('Location: http://localhost:' . $_SERVER['SERVER_PORT'] . '/steal/sink', true, 307);
} elseif ($scenario === 'noform') {
    echo '<html><body>Maintenance</body></html>';
} elseif ($scenario === 'fail500') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(500);
        echo 'Internal Server Error';
    } else {
        echo $form;
    }
} elseif ($path === "/$scenario/security-gui/login") {
    echo $form;
} elseif ($path === "/$scenario/login_check") {
    if ($scenario === 'ok' && ($_POST['p'] ?? '') === 'secret') {
        setcookie('session', '1', 0, '/');
    }
    header('Location: /' . $scenario . '/');
} elseif (($_COOKIE['session'] ?? '') !== '1') {
    header('Location: /' . $scenario . '/security-gui/login');
} elseif ($path === "/$scenario/sales/table") {
    header('Content-Type: application/json');
    echo '{"data":[]}';
} else {
    echo '<html><body><nav><a href="/' . $scenario . '/sales">Sales</a></nav><table data-ajax="/' . $scenario . '/sales/table"></table></body></html>';
}
PHP);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = $probe === false ? 0 : (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
if ($probe !== false) {
    fclose($probe);
}
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $smokeDir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes, $smokeDir);
$serverUp = false;
for ($attempt = 0; $port > 0 && $attempt < 50 && !$serverUp; $attempt++) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    $serverUp = $socket !== false;
    $serverUp ? fclose($socket) : usleep(100000);
}
check('smoke CLI: local test server started', $serverUp);
$smokeCreds = ['SPRYKER_BACKOFFICE_USER' => 'admin', 'SPRYKER_BACKOFFICE_PASSWORD' => 'secret'];
$smokeFiles = static fn(): bool => is_file($smokeState . '/backoffice-smoke-report.json') || is_file($smokeState . '/backoffice-smoke-baseline.json');
$base = 'http://127.0.0.1:' . $port;

[$smokeUnreachable, $smokeUnreachableOut] = run_script('backoffice-smoke.php', ['--url', 'http://127.0.0.1:1', '--timeout', '2', '--baseline'], $smokeDir, $smokeState, $smokeCreds);
check('smoke CLI: unreachable URL -> exit 2, no report or baseline', $smokeUnreachable === 2 && !$smokeFiles() && str_contains($smokeUnreachableOut, 'No report or baseline written'));
[$smokeNoForm] = run_script('backoffice-smoke.php', ['--url', $base . '/noform', '--baseline'], $smokeDir, $smokeState, $smokeCreds);
check('smoke CLI: login page without a form -> exit 2, no report or baseline', $smokeNoForm === 2 && !$smokeFiles());
[$smokeFail500] = run_script('backoffice-smoke.php', ['--url', $base . '/fail500'], $smokeDir, $smokeState, $smokeCreds);
check('smoke CLI: login POST answered with 500 -> exit 2, no report', $smokeFail500 === 2 && !$smokeFiles());
[$smokeBadCreds] = run_script('backoffice-smoke.php', ['--url', $base . '/ok', '--baseline'], $smokeDir, $smokeState, ['SPRYKER_BACKOFFICE_PASSWORD' => 'wrong'] + $smokeCreds);
check('smoke CLI: wrong password -> exit 2, no baseline', $smokeBadCreds === 2 && !$smokeFiles());
[$smokeOk, $smokeOkOut] = run_script('backoffice-smoke.php', ['--url', $base . '/ok', '--baseline'], $smokeDir, $smokeState, $smokeCreds);
$smokeBaseline = read_json($smokeState . '/backoffice-smoke-baseline.json');
check('smoke CLI: successful login -> exit 0, baseline written with pages and table endpoints', $smokeOk === 0 && ($smokeBaseline['pages'] ?? 0) === 2 && ($smokeBaseline['tables'] ?? 0) === 1);
check('smoke CLI: a successful baseline passes the baseline content check', bl_content_problem('backoffice-smoke-baseline.json', (string)@file_get_contents($smokeState . '/backoffice-smoke-baseline.json')) === null);
/** The test seam of the resolver (deploy-file.php): a name the map does not hold does not resolve. */
$smokeResolve = ['AIDEV_HOOK_TEST' => '1', 'AIDEV_RESOLVE_MAP' => (string)json_encode(['bo.public' => ['93.184.216.34'], 'bo.custom' => ['127.0.0.1']])];
[$smokeRemote, $smokeRemoteOut] = run_script('backoffice-smoke.php', ['--url', 'http://bo.public/ok', '--baseline'], $smokeDir, $smokeDir . '/.state-remote', $smokeCreds + $smokeResolve);
check('smoke CLI: a --url host that is not local -> exit 2, the host and what it resolves to, nothing requested', $smokeRemote === 2 && str_contains($smokeRemoteOut, '--url names a host that is not local: bo.public (resolves to 93.184.216.34)') && !is_file($smokeDir . '/.state-remote/backoffice-smoke-baseline.json'));
[$smokeCustom] = run_script('backoffice-smoke.php', ['--url', 'http://bo.custom:' . $port . '/ok', '--baseline'], $smokeDir, $smokeDir . '/.state-custom', $smokeCreds + $smokeResolve + ['http_proxy' => 'http://127.0.0.1:1', 'no_proxy' => '', 'NO_PROXY' => '']);
check('smoke CLI: a custom name that resolves to 127.0.0.1 -> local, requests at the checked address, no proxy', $smokeCustom === 0 && is_file($smokeDir . '/.state-custom/backoffice-smoke-baseline.json'));
foreach (['a login form action on another origin' => ['foreignform', '/foreignform/login_check'], 'a 307 of the login POST to another origin' => ['steal', '/steal/sink']] as $case => [$scenario, $sink]) {
    [$smokeLeak, $smokeLeakOut] = run_script('backoffice-smoke.php', ['--url', $base . '/' . $scenario, '--baseline'], $smokeDir, $smokeDir . '/.state-' . $scenario, $smokeCreds);
    check("smoke CLI: {$case} -> exit 2, the password not sent there", $smokeLeak === 2 && !str_contains((string)@file_get_contents($smokeDir . '/posts.log'), $sink . ' ') && str_contains($smokeLeakOut, 'No report or baseline written'));
}
if (is_resource($server)) {
    proc_terminate($server);
    proc_close($server);
}

// --- backoffice-smoke: a new table endpoint that answers 404 ---
require_once SCRIPT_DIR . '/bootstrap.php';
$boBaselineFile = $tmp . '/smoke-404/backoffice-smoke-baseline.json';
$boRow = static fn(string $path, string $kind, int $status): array => ['url' => 'http://bo.local' . $path, 'status' => $status, 'kind' => $kind, 'problem' => $status === 200 ? null : 'HTTP ' . $status];
write_file($boBaselineFile, json_encode(['results' => [$boRow('/cms-slot-gui/template-list', 'page', 200), $boRow('/cms-slot-gui/template-list/table', 'table', 200)]]));
$boFinish = static function (array $results) use ($tmp, $boBaselineFile): array {
    ob_start();
    $exit = bo_finish($results, $tmp . '/smoke-404/backoffice-smoke-report.json', 'http://bo.local', false, $tmp . '/smoke-404', $boBaselineFile);

    return [$exit, (string)ob_get_clean(), read_json($tmp . '/smoke-404/backoffice-smoke-report.json')];
};
[$bo404Exit, $bo404Out, $bo404Report] = $boFinish([$boRow('/cms-slot-gui/template-list', 'page', 200), $boRow('/cms-slot-gui/template-list/table', 'table', 200), $boRow('/cms-slot-gui/slot-list/table', 'table', 404)]);
check('smoke: a 404 on a table endpoint not in the baseline is listed apart, not a failure', $bo404Exit === 0 && ($bo404Report['problems'] ?? -1) === 0
    && ($bo404Report['newTableEndpointsNotFound'] ?? []) === ['http://bo.local/cms-slot-gui/slot-list/table']
    && str_contains($bo404Out, 'new table endpoints with HTTP 404 (not counted) 1') && str_contains($bo404Out, 'route parameter'));
[$boKnown404Exit] = $boFinish([$boRow('/cms-slot-gui/template-list', 'page', 200), $boRow('/cms-slot-gui/template-list/table', 'table', 404)]);
[$boNew500Exit] = $boFinish([$boRow('/cms-slot-gui/template-list', 'page', 200), $boRow('/cms-slot-gui/slot-list/table', 'table', 500)]);
check('smoke: a 404 on a baseline table endpoint and a 500 on a new one stay failures', $boKnown404Exit === 1 && $boNew500Exit === 1);

// --- check-constant-overrides ---
$constants = $tmp . '/constants';
$constantsState = $constants . '/.state';
write_file($constants . '/composer.json', "{}\n");
write_file($constants . '/config/Shared/config_default.php', "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = [\n    'Pyz',\n    'Acme',\n    'Missing',\n];\n");
write_file($constants . '/vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\nreturn array('Spryker\\\\' => array(\$vendorDir . '/spryker/spryker/src/Spryker'));\n");
write_file($constants . '/vendor/composer/autoload_classmap.php', "<?php\nreturn array();\n");
$vendorKernel = <<<'PHP'
<?php
namespace Spryker\Zed\Kernel;

abstract class AbstractBundleDependencyProvider
{
    protected const CHAIN_LIMIT = 5;
}
PHP;
$vendorFoo = fixture('constants/VendorFooDependencyProvider.php.fixture');
write_file($constants . '/vendor/spryker/spryker/src/Spryker/Zed/Kernel/AbstractBundleDependencyProvider.php', $vendorKernel);
write_file($constants . '/vendor/spryker/spryker/src/Spryker/Zed/Foo/FooDependencyProvider.php', $vendorFoo);
write_file($constants . '/vendor/spryker/spryker/src/Spryker/Zed/Bar/BarConfig.php', "<?php\nnamespace Spryker\\Zed\\Bar;\n\nclass BarConfig\n{\n    protected const TIMEOUT = 60;\n}\n");
write_file($constants . '/src/Pyz/Zed/Foo/FooDependencyProvider.php', fixture('constants/FooDependencyProvider.php.fixture'));
write_file($constants . '/src/Acme/Zed/Bar/BarConfig.php', "<?php\nnamespace Acme\\Zed\\Bar;\n\nclass BarConfig extends \\Spryker\\Zed\\Bar\\BarConfig\n{\n    protected const TIMEOUT = 30;\n}\n");
write_file($constants . '/src/Pyz/Zed/Foo/FooChildDependencyProvider.php', "<?php\nnamespace Pyz\\Zed\\Foo;\n\nclass FooChildDependencyProvider extends FooDependencyProvider\n{\n    protected const BATCH_SIZE = 700;\n}\n");

check('constants: project namespaces read from PROJECT_NAMESPACES, directories that do not exist dropped', spryker_upgrade_project_namespaces($constants) === ['Pyz', 'Acme']);
$parsedFoo = co_parse_classes($vendorFoo)[0] ?? [];
check('constants: parser reads class, parent and constants', ($parsedFoo['name'] ?? '') === 'Spryker\Zed\Foo\FooDependencyProvider' && ($parsedFoo['parent'] ?? '') === 'Spryker\Zed\Kernel\AbstractBundleDependencyProvider' && count($parsedFoo['constants'] ?? []) === 6);
check('constants: array() and [] with a trailing comma normalise alike', implode('', $parsedFoo['constants']['LIST']['tokens'] ?? []) === '[1,2]');

[$coNoSnapshot] = run_script('check-constant-overrides.php', [], $constants, $constantsState);
check('constants CLI: default run without a snapshot -> exit 2', $coNoSnapshot === 2);
[$coSnapCode, $coSnapOut] = run_script('check-constant-overrides.php', ['--snapshot'], $constants, $constantsState);
$coBaseline = read_json($constantsState . '/constant-overrides-baseline.json');
$coByKey = [];
foreach ($coBaseline['overrides'] ?? [] as $override) {
    $coByKey[$override['class'] . '::' . $override['constant']] = $override;
}
check('constants CLI: --snapshot exits 0 although values differ', $coSnapCode === 0 && str_contains($coSnapOut, '3 with a different value'));
check('constants: different value reported with project and core value and vendor file', ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::BATCH_SIZE']['same'] ?? true) === false
    && ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::BATCH_SIZE']['coreValue'] ?? '') === '100'
    && ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::BATCH_SIZE']['coreFile'] ?? '') === 'vendor/spryker/spryker/src/Spryker/Zed/Foo/FooDependencyProvider.php');
check('constants: same value is not a difference (quote style ignored)', ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::PLUGINS_FOO']['same'] ?? false) && ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::MODE']['same'] ?? false));
check('constants: self:: reference and concatenation resolved before comparing', ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::LABEL']['same'] ?? false) && ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::LABEL']['coreKind'] ?? '') === 'literal');
check('constants: a constant only the project declares is ignored', !isset($coByKey['Pyz\Zed\Foo\FooDependencyProvider::PROJECT_ONLY']));
check('constants: two-level vendor chain resolves the grandparent value', ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::CHAIN_LIMIT']['coreClass'] ?? '') === 'Spryker\Zed\Kernel\AbstractBundleDependencyProvider' && ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::CHAIN_LIMIT']['coreValue'] ?? '') === '5');
check('constants: second project namespace scanned, Config owned by Lane 4', ($coByKey['Acme\Zed\Bar\BarConfig::TIMEOUT']['lane'] ?? '') === 'Lane 4' && ($coByKey['Pyz\Zed\Foo\FooDependencyProvider::BATCH_SIZE']['lane'] ?? '') === 'Lane 3');
check('constants: a constant whose nearest declaration is a project class is not compared to vendor', !isset($coByKey['Pyz\Zed\Foo\FooChildDependencyProvider::BATCH_SIZE']));
[$coSameCode] = run_script('check-constant-overrides.php', [], $constants, $constantsState);
check('constants CLI: unchanged core -> exit 0', $coSameCode === 0);

write_file($constants . '/vendor/spryker/spryker/src/Spryker/Zed/Foo/FooDependencyProvider.php', str_replace(['BATCH_SIZE = 100', "MODE = 'strict'"], ['BATCH_SIZE = 200', "MODE = 'lenient'"], $vendorFoo));
write_file($constants . '/vendor/spryker/spryker/src/Spryker/Zed/Kernel/AbstractBundleDependencyProvider.php', str_replace('    protected const CHAIN_LIMIT = 5;' . "\n", '', $vendorKernel));
[$coChangedCode, $coChangedOut] = run_script('check-constant-overrides.php', [], $constants, $constantsState);
$coReport = read_json($constantsState . '/constant-overrides-report.json');
$coChanges = [];
foreach ($coReport['coreChanges'] ?? [] as $change) {
    $coChanges[$change['constant']] = $change;
}
check('constants CLI: core value changed under an override -> exit 1', $coChangedCode === 1 && str_contains($coChangedOut, 'CORE_VALUE_CHANGED'));
check('constants: changed core value reported with before and now', ($coChanges['BATCH_SIZE']['coreValueBefore'] ?? '') === '100' && ($coChanges['BATCH_SIZE']['coreValueNow'] ?? '') === '200');
check('constants: project value equal to the old core value is reported when core moves', ($coChanges['MODE']['type'] ?? '') === 'CORE_VALUE_CHANGED' && ($coChanges['MODE']['projectValue'] ?? '') === "'strict'");
check('constants: core constant removed under an override reported', ($coChanges['CHAIN_LIMIT']['type'] ?? '') === 'CORE_CONSTANT_REMOVED');
check('constants: exactly three core changes', count($coChanges) === 3);
[$coBadArg] = run_script('check-constant-overrides.php', ['--bogus'], $constants, $constantsState);
check('constants CLI: unknown argument -> exit 2', $coBadArg === 2);

// --- check-constant-overrides: interfaces ---
$ifaces = $tmp . '/constants-interfaces';
$ifacesState = $ifaces . '/.state';
$ifacesVendor = $ifaces . '/vendor/spryker/spryker/src/Spryker';
write_file($ifaces . '/composer.json', "{}\n");
write_file($ifaces . '/vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\nreturn array('Spryker\\\\' => array(\$vendorDir . '/spryker/spryker/src/Spryker'));\n");
write_file($ifaces . '/vendor/composer/autoload_classmap.php', "<?php\nreturn array();\n");
$vendorLimits = <<<'PHP'
<?php
namespace Spryker\Zed\Baz\Dependency;

interface BazLimitsInterface
{
    public const PAGE_SIZE = 20;
    final public const HARD_CAP = 1000;
}
PHP;
write_file($ifacesVendor . '/Zed/Baz/Dependency/BazLimitsInterface.php', $vendorLimits);
write_file($ifacesVendor . '/Zed/Baz/Dependency/BazPagingInterface.php', "<?php\nnamespace Spryker\\Zed\\Baz\\Dependency;\n\ninterface BazPagingInterface extends \\Countable, BazLimitsInterface\n{\n    public const ORDER = 'asc';\n}\n");
write_file($ifacesVendor . '/Zed/Baz/Business/BazReader.php', "<?php\nnamespace Spryker\\Zed\\Baz\\Business;\n\nuse Spryker\\Zed\\Baz\\Dependency\\BazPagingInterface;\n\nclass BazReader implements BazPagingInterface\n{\n    public const PAGE_SIZE = 25;\n\n    public function count(): int\n    {\n        return 0;\n    }\n}\n");
write_file($ifacesVendor . '/Shared/Foo/FooConstants.php', "<?php\nnamespace Spryker\\Shared\\Foo;\n\ninterface FooConstants\n{\n    public const FOO_HOST = 'FOO_HOST';\n}\n");
write_file($ifaces . '/src/Pyz/Zed/Baz/Business/BazWriter.php', "<?php\nnamespace Pyz\\Zed\\Baz\\Business;\n\nuse Spryker\\Zed\\Baz\\Dependency\\BazLimitsInterface;\n\nclass BazWriter implements BazLimitsInterface\n{\n    public const PAGE_SIZE = 40;\n    public const HARD_CAP = 500;\n}\n");
write_file($ifaces . '/src/Pyz/Zed/Baz/Business/BazReader.php', "<?php\nnamespace Pyz\\Zed\\Baz\\Business;\n\nclass BazReader extends \\Spryker\\Zed\\Baz\\Business\\BazReader\n{\n    public const PAGE_SIZE = 50;\n    public const ORDER = 'desc';\n}\n");
write_file($ifaces . '/src/Pyz/Shared/Foo/FooConstants.php', "<?php\nnamespace Pyz\\Shared\\Foo;\n\ninterface FooConstants extends \\Spryker\\Shared\\Foo\\FooConstants\n{\n    public const FOO_HOST = 'PYZ_FOO_HOST';\n    public const PROJECT_KEY = 'PROJECT_KEY';\n}\n");
write_file($ifaces . '/src/Pyz/Zed/Baz/Dependency/BazOptionsInterface.php', "<?php\nnamespace Pyz\\Zed\\Baz\\Dependency;\n\nuse Spryker\\Zed\\Baz\\Dependency\\BazPagingInterface;\n\ninterface BazOptionsInterface extends \\Countable, BazPagingInterface\n{\n    public const PAGE_SIZE = 20;\n}\n");

$parsedLimits = co_parse_classes($vendorLimits)[0] ?? [];
check('constants: parser reads an interface and the final modifier of its constants', ($parsedLimits['kind'] ?? '') === 'interface'
    && ($parsedLimits['constants']['HARD_CAP']['final'] ?? false) === true && ($parsedLimits['constants']['PAGE_SIZE']['final'] ?? true) === false);
$parsedOptions = co_parse_classes((string)file_get_contents($ifaces . '/src/Pyz/Zed/Baz/Dependency/BazOptionsInterface.php'))[0] ?? [];
check('constants: parser reads every interface an interface extends', ($parsedOptions['interfaces'] ?? []) === ['Countable', 'Spryker\Zed\Baz\Dependency\BazPagingInterface'] && array_key_exists('parent', $parsedOptions) && $parsedOptions['parent'] === null);

[$ifSnapCode] = run_script('check-constant-overrides.php', ['--snapshot'], $ifaces, $ifacesState);
$ifByKey = [];
foreach (read_json($ifacesState . '/constant-overrides-baseline.json')['overrides'] ?? [] as $override) {
    $ifByKey[$override['class'] . '::' . $override['constant']] = $override;
}
$writerPage = $ifByKey['Pyz\Zed\Baz\Business\BazWriter::PAGE_SIZE'] ?? [];
check('constants: class implementing a vendor interface with a differing constant reported', $ifSnapCode === 0 && ($writerPage['same'] ?? true) === false
    && ($writerPage['coreClass'] ?? '') === 'Spryker\Zed\Baz\Dependency\BazLimitsInterface' && ($writerPage['coreValue'] ?? '') === '20'
    && ($writerPage['sourceKind'] ?? '') === 'class' && ($writerPage['coreSourceKind'] ?? '') === 'interface' && ($writerPage['lane'] ?? '') === 'Lane 1');
check('constants: final core constant flagged', ($ifByKey['Pyz\Zed\Baz\Business\BazWriter::HARD_CAP']['coreFinal'] ?? false) === true && ($writerPage['coreFinal'] ?? true) === false);
check('constants: nearest declaration wins (vendor parent class before its interface)', ($ifByKey['Pyz\Zed\Baz\Business\BazReader::PAGE_SIZE']['coreValue'] ?? '') === '25'
    && ($ifByKey['Pyz\Zed\Baz\Business\BazReader::PAGE_SIZE']['coreSourceKind'] ?? '') === 'class');
check('constants: interface constant reached through the vendor parent class', ($ifByKey['Pyz\Zed\Baz\Business\BazReader::ORDER']['coreClass'] ?? '') === 'Spryker\Zed\Baz\Dependency\BazPagingInterface'
    && ($ifByKey['Pyz\Zed\Baz\Business\BazReader::ORDER']['same'] ?? true) === false);
$fooHost = $ifByKey['Pyz\Shared\Foo\FooConstants::FOO_HOST'] ?? [];
check('constants: project interface extending a vendor interface reported, Constants owned by Lane 4', ($fooHost['sourceKind'] ?? '') === 'interface'
    && ($fooHost['coreValue'] ?? '') === "'FOO_HOST'" && ($fooHost['same'] ?? true) === false && ($fooHost['lane'] ?? '') === 'Lane 4'
    && !isset($ifByKey['Pyz\Shared\Foo\FooConstants::PROJECT_KEY']));
$optionsPage = $ifByKey['Pyz\Zed\Baz\Dependency\BazOptionsInterface::PAGE_SIZE'] ?? [];
check('constants: interface-of-interface chain resolves the declaring vendor interface', ($optionsPage['coreClass'] ?? '') === 'Spryker\Zed\Baz\Dependency\BazLimitsInterface'
    && ($optionsPage['same'] ?? false) === true && ($optionsPage['sourceKind'] ?? '') === 'interface');
[$ifSameCode] = run_script('check-constant-overrides.php', [], $ifaces, $ifacesState);
check('constants CLI: unchanged core interfaces -> exit 0', $ifSameCode === 0);

write_file($ifacesVendor . '/Zed/Baz/Dependency/BazLimitsInterface.php', str_replace('PAGE_SIZE = 20', 'PAGE_SIZE = 30', $vendorLimits));
[$ifChangedCode, $ifChangedOut] = run_script('check-constant-overrides.php', [], $ifaces, $ifacesState);
$ifChanges = [];
foreach (read_json($ifacesState . '/constant-overrides-report.json')['coreChanges'] ?? [] as $change) {
    $ifChanges[$change['class'] . '::' . $change['constant']] = $change;
}
check('constants CLI: core interface value changed under an override -> exit 1', $ifChangedCode === 1 && str_contains($ifChangedOut, 'CORE_VALUE_CHANGED'));
check('constants: interface value change reported for the implementing class and the extending interface', count($ifChanges) === 2
    && ($ifChanges['Pyz\Zed\Baz\Business\BazWriter::PAGE_SIZE']['coreValueNow'] ?? '') === '30'
    && ($ifChanges['Pyz\Zed\Baz\Dependency\BazOptionsInterface::PAGE_SIZE']['coreValueBefore'] ?? '') === '20'
    && ($ifChanges['Pyz\Zed\Baz\Dependency\BazOptionsInterface::PAGE_SIZE']['sourceKind'] ?? '') === 'interface');

// --- check-constant-overrides: a new overlap with the same value ---
$vendorFooConstants = "<?php\nnamespace Spryker\\Shared\\Foo;\n\ninterface FooConstants\n{\n    public const FOO_HOST = 'FOO_HOST';\n    public const PROJECT_KEY = '%s';\n}\n";
write_file($ifacesVendor . '/Shared/Foo/FooConstants.php', sprintf($vendorFooConstants, 'PROJECT_KEY'));
[, $ifSameOverlapOut] = run_script('check-constant-overrides.php', [], $ifaces, $ifacesState);
check('constants: a new overlap with the project value is reported as NEW_OVERLAP_SAME_VALUE', str_contains($ifSameOverlapOut, 'new overlaps 0, new overlaps with the same value 1')
    && str_contains($ifSameOverlapOut, "NEW_OVERLAP_SAME_VALUE Pyz\\Shared\\Foo\\FooConstants::PROJECT_KEY: core now declares the same value 'PROJECT_KEY', no behaviour change"));
write_file($ifacesVendor . '/Shared/Foo/FooConstants.php', sprintf($vendorFooConstants, 'CORE_KEY'));
[, $ifOverlapOut] = run_script('check-constant-overrides.php', [], $ifaces, $ifacesState);
check('constants: a new overlap with another value stays NEW_OVERLAP', str_contains($ifOverlapOut, 'new overlaps 1, new overlaps with the same value 0') && str_contains($ifOverlapOut, 'NEW_OVERLAP Pyz\\Shared\\Foo\\FooConstants::PROJECT_KEY'));

// --- storage-search-counts ---
$compareRows = array_column(ssc_compare(
    ['a_storage' => 10, 'b_search' => 5, 'c_storage' => 3, 'd_storage' => 4, 'f_storage' => 0],
    ['a_storage' => 10, 'b_search' => 2, 'd_storage' => 0, 'e_search' => 7, 'f_storage' => 0]
), null, 'table');
check('counts compare: equal table is same, not failing', ($compareRows['a_storage']['status'] ?? '') === 'same' && !($compareRows['a_storage']['failing'] ?? true));
check('counts compare: drop reported with delta and failing', ($compareRows['b_search']['status'] ?? '') === 'dropped' && ($compareRows['b_search']['delta'] ?? 0) === -3 && ($compareRows['b_search']['failing'] ?? false));
check('counts compare: disappeared table failing', ($compareRows['c_storage']['status'] ?? '') === 'disappeared' && ($compareRows['c_storage']['failing'] ?? false));
check('counts compare: rows before and 0 after is emptied, failing', ($compareRows['d_storage']['status'] ?? '') === 'emptied' && ($compareRows['d_storage']['failing'] ?? false));
check('counts compare: new table is informational', ($compareRows['e_search']['status'] ?? '') === 'appeared' && !($compareRows['e_search']['failing'] ?? true));
check('counts compare: empty before and after is same', ($compareRows['f_storage']['status'] ?? '') === 'same');
$dockerEnv = ['SPRYKER_DB_ENGINE' => 'pgsql', 'SPRYKER_DB_HOST' => 'database', 'SPRYKER_DB_PORT' => '5432', 'SPRYKER_DB_DATABASE' => 'eu-docker', 'SPRYKER_DB_USERNAME' => 'spryker', 'SPRYKER_DB_PASSWORD' => 'pw', 'OTHER_PW' => 'other'];
$pgConnection = ssc_connection([], $dockerEnv);
check('counts connection: Docker SDK variables build a pgsql DSN', $pgConnection['dsn'] === 'pgsql:host=database;port=5432;dbname=eu-docker' && $pgConnection['user'] === 'spryker' && $pgConnection['password'] === 'pw');
$overridden = ssc_connection(['dsn' => 'mysql:host=db;dbname=shop', 'user' => 'root', 'password-env' => 'OTHER_PW'], $dockerEnv);
check('counts connection: --dsn, --user and --password-env override', $overridden['engine'] === 'mysql' && $overridden['database'] === 'shop' && $overridden['user'] === 'root' && $overridden['password'] === 'other');

$counts = $tmp . '/counts';
$countsState = $counts . '/.spryker-upgrade/state';
write_file($counts . '/composer.json', "{}\n");
mkdir($countsState, 0777, true);
copy(SCRIPT_DIR . '/storage-search-counts.php', $countsState . '/storage-search-counts.php');
$sqliteFile = $counts . '/db.sqlite';
$countsScript = $countsState . '/storage-search-counts.php';
write_file($counts . '/data/import/common/a.yml', "data_entities: []\n");
// A local management API: answers api/queues from a file and records the Authorization header it got.
$brokerDir = $counts . '/broker';
mkdir($brokerDir . '/api', 0777, true);
write_file($brokerDir . '/api/queues', '[{"name":"publish.page","messages":0},{"name":"event","messages":0}]');
write_file($brokerDir . '/router.php', "<?php\nfile_put_contents(__DIR__ . '/auth.txt', getallheaders()['Authorization'] ?? 'none');\nif (str_starts_with(\$_SERVER['REQUEST_URI'], '/redirect/')) {\n    header('Location: /api/queues', true, 302);\n    exit;\n}\nheader('Content-Type: application/json');\nreadfile(__DIR__ . '/api/queues');\n");
$portProbe = stream_socket_server('tcp://127.0.0.1:0');
$brokerPort = (int)substr((string)strrchr((string)stream_socket_get_name($portProbe, false), ':'), 1);
fclose($portProbe);
$brokerServer = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $brokerPort, $brokerDir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $brokerPipes);
for ($attempt = 0; $attempt < 50 && ($probe = @fsockopen('127.0.0.1', $brokerPort)) === false; $attempt++) {
    usleep(100000);
}
if (is_resource($probe)) {
    fclose($probe);
}
$brokerUrl = 'http://127.0.0.1:' . $brokerPort;
$runCounts = static function (array $args, array $env = []) use ($countsScript, $counts, $brokerUrl): array {
    if (in_array('--snapshot', $args, true) && !in_array('--broker-url', $args, true) && !isset($env['SPRYKER_BROKER_API_HOST'])) {
        $args = array_merge($args, ['--broker-url', $brokerUrl]);
    }
    $process = proc_open(array_merge([PHP_BINARY, $countsScript], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $counts, array_merge(getenv(), $env));
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
};
if (extension_loaded('pdo_sqlite')) {
    $sqlite = new PDO('sqlite:' . $sqliteFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sqlite->exec('CREATE TABLE spy_product_abstract_storage (id INTEGER); CREATE TABLE spy_product_page_search (id INTEGER); CREATE TABLE spy_product (id INTEGER); CREATE TABLE spy_storage_log (id INTEGER)');
    $sqlite->exec('INSERT INTO spy_product_abstract_storage VALUES (1), (2), (3); INSERT INTO spy_product_page_search VALUES (1), (2); INSERT INTO spy_product VALUES (1)');
    check('counts: only *_storage and *_search tables counted', ssc_count_tables($sqlite, 'sqlite') === ['spy_product_abstract_storage' => 3, 'spy_product_page_search' => 2]);
    [$snapBefore] = $runCounts(['--snapshot', 'before', '--dsn', 'sqlite:' . $sqliteFile]);
    $beforeSnapshot = read_json($countsState . '/storage-search-counts-before.json');
    check('counts CLI: --snapshot writes the file next to itself with label, engine, table count and total rows', $snapBefore === 0 && ($beforeSnapshot['label'] ?? '') === 'before' && ($beforeSnapshot['engine'] ?? '') === 'sqlite' && ($beforeSnapshot['tableCount'] ?? 0) === 2 && ($beforeSnapshot['totalRows'] ?? 0) === 5);
    check('counts CLI: snapshot passes the baseline content check', bl_content_problem('storage-search-counts-before.json', (string)file_get_contents($countsState . '/storage-search-counts-before.json')) === null);
    $sqlite->exec('CREATE TABLE spy_cms_block_storage (id INTEGER); INSERT INTO spy_cms_block_storage VALUES (1)');
    $runCounts(['--snapshot', 'grown', '--dsn', 'sqlite:' . $sqliteFile]);
    [$cmpGrown, $cmpGrownOut] = $runCounts(['--compare', 'before', 'grown']);
    check('counts CLI: a new table is informational -> exit 0', $cmpGrown === 0 && str_contains($cmpGrownOut, 'APPEARED'));
    [$cmpSame] = $runCounts(['--compare', 'before', 'before']);
    check('counts CLI: equal snapshots -> exit 0', $cmpSame === 0);
    $sqlite->exec('DELETE FROM spy_product_abstract_storage WHERE id > 1');
    $runCounts(['--snapshot', 'after', '--dsn', 'sqlite:' . $sqliteFile]);
    [$cmpDrop, $cmpDropOut] = $runCounts(['--compare', 'before', 'after']);
    $countsReport = read_json($countsState . '/storage-search-counts-report.json');
    check('counts CLI: a table that lost rows -> exit 1, report written', $cmpDrop === 1 && str_contains($cmpDropOut, 'DROPPED') && ($countsReport['failing'] ?? 0) === 1);
    $sqlite->exec('DROP TABLE spy_product_page_search');
    $runCounts(['--snapshot', 'gone', '--dsn', 'sqlite:' . $sqliteFile]);
    [$cmpGone, $cmpGoneOut] = $runCounts(['--compare', $countsState . '/storage-search-counts-grown.json', 'gone']);
    check('counts CLI: a disappeared table -> exit 1 (path and label accepted)', $cmpGone === 1 && str_contains($cmpGoneOut, 'DISAPPEARED'));
    $sqlite = null;
} else {
    check('counts: pdo_sqlite available for the counting tests', false);
}
// publish precondition: queues drained, same inputs
check('counts: queue lengths read through the replaceable probe', ssc_queue_lengths([], 'http://broker', static fn (string $u, ?string $c): string => '[{"name":"a","messages":2},{"name":"b","messages":0}]') === ['a' => 2, 'b' => 0]);
check('counts: no broker host and no url -> null', ssc_queue_lengths([], null) === null);
foreach (['error body' => '{"error":"not_authorized","reason":"Login failed"}', 'empty list' => '[]', 'not JSON' => 'x', 'no count' => '[{"name":"a"}]', 'string count' => '[{"name":"a","messages":"many"}]'] as $case => $body) {
    check("counts: broker answer '$case' -> null (exit 2)", ssc_queue_lengths([], 'http://broker', static fn (string $u, ?string $c): string => $body) === null);
}
check('counts: no messages field -> ready + unacknowledged', ssc_queue_lengths([], 'http://broker', static fn (string $u, ?string $c): string => '[{"name":"publish","messages_ready":5,"messages_unacknowledged":1}]') === ['publish' => 6]);
check('counts: the same queue name in two vhosts keeps both counts', ssc_queue_lengths([], 'http://broker', static fn (string $u, ?string $c): string => '[{"vhost":"/eu","name":"event","messages":4},{"vhost":"/us","name":"event","messages":0}]') === ['/eu/event' => 4, '/us/event' => 0]);
$brokerEnv = ['SPRYKER_BROKER_HOST' => 'rabbit', 'SPRYKER_BROKER_USERNAME' => 'spryker', 'SPRYKER_BROKER_PASSWORD' => 'secret'];
$sentTo = [];
$recordFetch = static function (string $url, ?string $credentials) use (&$sentTo): string {
    $sentTo[] = [$url, $credentials];

    return '[{"name":"a","messages":0}]';
};
ssc_queue_lengths($brokerEnv, null, $recordFetch);
ssc_queue_lengths($brokerEnv, 'http://other-host:15672', $recordFetch);
ssc_queue_lengths($brokerEnv, 'https://own:pw@other-host', $recordFetch);
check('counts: env credentials go to the env broker host only', ($sentTo[0] ?? null) === ['http://rabbit:15672/api/queues', 'spryker:secret'] && ($sentTo[1] ?? null) === ['http://other-host:15672/api/queues', null]);
check('counts: --broker-url user info is sent instead of the env credentials, not in the URL', ($sentTo[2] ?? null) === ['https://other-host/api/queues', 'own:pw']);
$sentTo = [];
ssc_queue_lengths($brokerEnv, 'http://rabbit:15672/', $recordFetch);
ssc_queue_lengths($brokerEnv, 'http://RABBIT:9999', $recordFetch);
ssc_queue_lengths($brokerEnv, 'http://rabbit', $recordFetch);
ssc_queue_lengths($brokerEnv + ['SPRYKER_BROKER_API_PORT' => '8080'], 'http://rabbit:8080', $recordFetch);
check('counts: env credentials go to the env broker host and port only', array_column($sentTo, 1) === ['spryker:secret', null, null, 'spryker:secret']);
$sentTo = [];
foreach (['file://' . $brokerDir, 'ftp://rabbit', 'php://input'] as $badUrl) {
    check("counts: broker URL '$badUrl' is refused without a request", ssc_queue_lengths($brokerEnv, $badUrl, $recordFetch) === null && $sentTo === []);
}
[$snapFile, $snapFileOut] = $runCounts(['--snapshot', 'fileurl', '--dsn', 'sqlite:' . $sqliteFile, '--broker-url', 'file://' . $brokerDir]);
check('counts CLI: a file:// --broker-url -> exit 2, no snapshot', $snapFile === 2 && str_contains($snapFileOut, 'http') && !is_file($countsState . '/storage-search-counts-fileurl.json'));
@unlink($brokerDir . '/auth.txt');
$runCounts(['--snapshot', 'otherhost', '--dsn', 'sqlite:' . $sqliteFile], $brokerEnv);
check('counts CLI: --broker-url to another host gets no Authorization header', is_file($brokerDir . '/auth.txt') && file_get_contents($brokerDir . '/auth.txt') === 'none');
$runCounts(['--snapshot', 'envhost', '--dsn', 'sqlite:' . $sqliteFile], $brokerEnv + ['SPRYKER_BROKER_API_HOST' => '127.0.0.1', 'SPRYKER_BROKER_API_PORT' => (string)$brokerPort]);
check('counts CLI: the env broker host gets the env credentials', file_get_contents($brokerDir . '/auth.txt') === 'Basic ' . base64_encode('spryker:secret'));
[$snapRedirect, $snapRedirectOut] = $runCounts(['--snapshot', 'redirect', '--dsn', 'sqlite:' . $sqliteFile, '--broker-url', $brokerUrl . '/redirect']);
check('counts CLI: a broker redirect is not followed -> exit 2 naming the host, no snapshot', $snapRedirect === 2 && str_contains($snapRedirectOut, 'redirect') && str_contains($snapRedirectOut, '127.0.0.1') && !is_file($countsState . '/storage-search-counts-redirect.json'));
write_file($brokerDir . '/api/queues', '[{"name":"publish.page","messages":3}]');
[$snapBusy, $snapBusyOut] = $runCounts(['--snapshot', 'busy', '--dsn', 'sqlite:' . $sqliteFile]);
check('counts CLI: a queue with messages -> exit 1, no snapshot written', $snapBusy === 1 && str_contains($snapBusyOut, 'REFUSED') && !is_file($countsState . '/storage-search-counts-busy.json'));
write_file($brokerDir . '/api/queues', '[{"name":"publish.page","messages":0},{"name":"publish.page.error","messages":2}]');
[$snapError, $snapErrorOut] = $runCounts(['--snapshot', 'errq', '--dsn', 'sqlite:' . $sqliteFile]);
check('counts CLI: only an .error queue with messages -> snapshot written, queue named in a NOTE', $snapError === 0 && str_contains($snapErrorOut, 'NOTE: error queue publish.page.error holds 2') && (read_json($countsState . '/storage-search-counts-errq.json')['errorQueues'] ?? []) === ['publish.page.error' => 2]);
write_file($brokerDir . '/api/queues', '[{"name":"publish.page","messages":0}]');
$noImport = $tmp . '/counts-no-import';
mkdir($noImport, 0777, true);
[$snapNoYml, $snapNoYmlOut] = $runCounts(['--snapshot', 'noyml', '--dsn', 'sqlite:' . $sqliteFile, '--project', $noImport]);
check('counts CLI: a project root without data/import yml -> exit 2, no snapshot', $snapNoYml === 2 && str_contains($snapNoYmlOut, '--project') && !is_file($countsState . '/storage-search-counts-noyml.json'));
write_file($counts . '/data/import/a/b/c/deep.yml', "data_entities: []\n");
$deepHash = ssc_inputs_hash($counts);
write_file($counts . '/data/import/a/b/c/deep.yml', "data_entities: [x]\n");
check('counts: a yml deeper than 3 levels is in the inputs hash', $deepHash !== null && ssc_inputs_hash($counts) !== $deepHash);
write_file($counts . '/data/import/common/a.yml', "data_entities: []\n");
write_file($counts . '/config/Shared/stores.php', "<?php return [];\n");
$runCounts(['--snapshot', 'in1', '--dsn', 'sqlite:' . $sqliteFile, '--project', $counts]);
$runCounts(['--snapshot', 'in2', '--dsn', 'sqlite:' . $sqliteFile, '--project', $counts]);
[$cmpInSame] = $runCounts(['--compare', 'in1', 'in2']);
write_file($counts . '/config/Shared/stores.php', "<?php return ['DE' => []];\n");
$runCounts(['--snapshot', 'in3', '--dsn', 'sqlite:' . $sqliteFile, '--project', $counts]);
[$cmpInDiff, $cmpInDiffOut] = $runCounts(['--compare', 'in1', 'in3']);
check('counts CLI: same inputs hash -> compare runs, exit 0', $cmpInSame === 0);
check('counts CLI: changed store list -> compare refuses with exit 1', $cmpInDiff === 1 && str_contains($cmpInDiffOut, 'REFUSED'));
[$snapNoLabel] = $runCounts(['--snapshot']);
check('counts CLI: --snapshot without a label -> exit 2', $snapNoLabel === 2);
[$snapNoEnv] = $runCounts(['--snapshot', 'x'], ['SPRYKER_DB_HOST' => '', 'SPRYKER_DB_DATABASE' => '']);
check('counts CLI: no Docker SDK variables and no --dsn -> exit 2', $snapNoEnv === 2);
[$cmpMissing, $cmpMissingOut] = $runCounts(['--compare', 'before', 'nope']);
check('counts CLI: a missing snapshot -> exit 2', $cmpMissing === 2);
check('counts CLI: a missing snapshot names the file sync flush and the compare in the container', str_contains($cmpMissingOut, 'mutagen sync flush --all') && str_contains($cmpMissingOut, '--compare in the container'));
[$noMode] = $runCounts([]);
check('counts CLI: no mode -> exit 2', $noMode === 2);
proc_terminate($brokerServer);
proc_close($brokerServer);

// --- check-performance: ProductGroupWidget after shop-ui 1.103.0 ---
check('performance: front matter with "Å---" (byte 0x85) does not end early', pf_front_matter_title("---\nsummary: Å---\ntitle: Real\n---\n") === 'Real');
$perf = $tmp . '/perf';
$perfState = $perf . '/.state';
$lock = static fn(array $versions): string => json_encode(['packages' => array_map(static fn(string $n, string $v): array => ['name' => $n, 'version' => $v], array_keys($versions), $versions)]);
$lockNow = ['spryker-shop/shop-ui' => '1.102.0', 'spryker-shop/product-group-widget' => '1.12.0'];
write_file($perf . '/composer.json', "{}\n");
write_file($perf . '/composer.lock', $lock($lockNow));
write_file($perf . '/config/Shared/config_default.php', "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz'];\n");
mkdir($perf . '/src/Pyz', 0777, true);
[$perfCode, $perfOut] = run_script('check-performance.php', [], $perf, $perfState);
$perfReport = read_json($perfState . '/performance-report.json');
check('performance CLI: no Phase 0 lock -> crossing not checked, exit 0', $perfCode === 0 && array_key_exists('crossed', $perfReport['productGroupWidget'] ?? []) && $perfReport['productGroupWidget']['crossed'] === null && str_contains($perfOut, 'not checked'));

write_file($perfState . '/composer.lock.before', $lock(['spryker-shop/shop-ui' => '1.100.0', 'spryker-shop/product-group-widget' => '1.11.0']));
write_file($perf . '/composer.lock', $lock(['spryker-shop/shop-ui' => '1.103.0'] + $lockNow));
write_file($perf . '/data/import/local/full_EU.yml', "version: 0\n\nactions:\n  - data_entity: product-group\n    source: data/import/common/product_group.csv\n");
write_file($perf . '/data/import/common/product_group.csv', "group_key,abstract_sku,position\ngroup_key_1,001,0\n");
$productItem = $perf . '/src/Pyz/Yves/ShopUi/Theme/default/components/molecules/product-item/product-item.twig';
write_file($productItem, "{% extends molecule('product-item', '@SprykerShop:ShopUi') %}\n{% block colors %}{% widget 'ProductGroupColorWidget' args [1] use view('product-item-color-selector', 'ProductGroupWidget') only %}{% endwidget %}{% endblock %}\n");
[$perfLostCode, $perfLostOut] = run_script('check-performance.php', [], $perf, $perfState);
$perfReport = read_json($perfState . '/performance-report.json');
check('performance CLI: shop-ui crossed 1.103.0, groups imported, no template renders the widget -> exit 1', $perfLostCode === 1 && str_contains($perfLostOut, 'FOUND'));
check('performance: product group usage evidence from the import manifest', str_contains(implode(' ', $perfReport['productGroupWidget']['productGroups']['evidence'] ?? []), 'full_EU.yml'));
check('performance: ProductGroupColorWidget and view(..., ProductGroupWidget) do not count as rendering the widget', ($perfReport['productGroupWidget']['templates']['product-item'][0]['rendersWidget'] ?? true) === false);
write_file($perf . '/src/Pyz/Yves/ShopUi/Theme/default/components/molecules/product-card/product-card.twig', "{% block groups %}{% widget 'ProductGroupWidget' args [data.abstractId] only %}{% endwidget %}{% endblock %}\n");
[$perfRenderedCode] = run_script('check-performance.php', [], $perf, $perfState);
check('performance CLI: a project template renders ProductGroupWidget -> exit 0', $perfRenderedCode === 0);
unlink($perf . '/src/Pyz/Yves/ShopUi/Theme/default/components/molecules/product-card/product-card.twig');
write_file($perf . '/data/import/common/product_group.csv', "group_key,abstract_sku,position\n");
[$perfNoGroupsCode] = run_script('check-performance.php', [], $perf, $perfState);
check('performance CLI: no product groups imported -> exit 0', $perfNoGroupsCode === 0);
write_file($perfState . '/storage-search-counts-before.json', json_encode(['tables' => ['spy_product_abstract_group_storage' => 4], 'totalRows' => 4]));
[$perfRowsCode] = run_script('check-performance.php', [], $perf, $perfState);
check('performance CLI: group storage rows in the before snapshot count as product groups used -> exit 1', $perfRowsCode === 1);
[$perfBadLock] = run_script('check-performance.php', ['--before-lock', $perf . '/nope.lock'], $perf, $perfState);
check('performance CLI: missing --before-lock file -> exit 2', $perfBadLock === 2);

// --- check-performance: code-pattern candidates ---
write_file($perf . '/src/Pyz/Zed/Demo/Business/DemoWriter.php', "<?php\nclass DemoWriter\n{\n    public function write(array \$ids): void\n    {\n        foreach (\$ids as \$id) {\n            \$entity = SpyDemoQuery::create()->filterById(\$id)->findOne();\n            \$data = \$this->storageClient->get('demo:' . \$id);\n        }\n        \$entity->save();\n        \$keys = \$this->storageClient->getKeys('demo:*');\n    }\n}\n");
[$scanCode] = run_script('check-performance.php', ['--scan-code'], $perf, $perfState);
$scan = read_json($perfState . '/performance-code-scan.json')['candidates'] ?? [];
check('performance --scan-code: a query and a storage read inside a loop body are candidates', $scanCode === 0 && count($scan['query-in-loop'] ?? []) === 1 && str_contains($scan['query-in-loop'][0], 'DemoWriter.php:7') && count($scan['storage-read-in-loop'] ?? []) === 1);
check('performance --scan-code: a save after the loop is no candidate; a key scan anywhere is', ($scan['entity-save-in-loop'] ?? null) === [] && count($scan['storage-key-scan'] ?? []) === 1);

// --- check-performance: page list from the guideline index, status file, gate ---
$docs = $tmp . '/perf-docs';
$guideDir = $docs . '/docs/dg/dev/guidelines/performance-guidelines';
$page = static fn(string $title): string => "---\ntitle: $title\ntemplate: concept-topic-template\n---\n\nBody.\n";
write_file($guideDir . '/performance-guidelines.md', $page('Performance guidelines')
    . "- [Alpha](/docs/dg/dev/guidelines/performance-guidelines/alpha.html) for alpha.\n"
    . "- [Beta](https://docs.spryker.com/docs/dg/dev/guidelines/performance-guidelines/beta.html#section) for beta.\n"
    . "- [Order page](/docs/pbc/all/order/latest/order-page.html) outside the folder.\n"
    . "- [Alpha again](/docs/dg/dev/guidelines/performance-guidelines/alpha.html) and [elsewhere](https://example.com/x.html).\n");
write_file($guideDir . '/alpha.md', $page('Alpha guidelines'));
write_file($guideDir . '/beta.md', $page('Beta guidelines'));
write_file($docs . '/docs/pbc/all/order/latest/order-page.md', $page('Order page performance'));
write_file($guideDir . '/elastic/ram-batch.md', $page('RAM-aware batches'));
write_file($guideDir . '/unlinked.md', $page('Unlinked guideline'));
$perfStatusFile = $perfState . '/performance-fixes.json';
@unlink($perfStatusFile);

[$verifyNoFile] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: no status file -> exit 1', $verifyNoFile === 1);
[$initNoDocs] = run_script('check-performance.php', ['--init', '--docs', $tmp . '/no-docs'], $perf, $perfState);
check('performance --init: no guideline index in the docs copy -> exit 2', $initNoDocs === 2);
[$initCode, $initOut] = run_script('check-performance.php', ['--init', '--docs', $docs], $perf, $perfState);
$status = read_json($perfStatusFile);
check('performance --init: linked pages in index order, then folder pages incl. subfolders -> 5 pages', $initCode === 0 && array_keys($status['pages'] ?? []) === ['alpha', 'beta', 'order-page', 'ram-batch', 'unlinked']);
check('performance --init: each page pending, empty fixes, title from front matter, source recorded', array_unique(array_column($status['pages'], 'status')) === ['pending'] && array_unique(array_map('count', array_column($status['pages'], 'fixes'))) === [0] && ($status['pages']['order-page']['title'] ?? '') === 'Order page performance' && ($status['pages']['unlinked']['source'] ?? '') === 'folder' && ($status['pages']['beta']['source'] ?? '') === 'index');
[$verifyPending, $verifyPendingOut] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: a pending page -> exit 1', $verifyPending === 1 && str_contains($verifyPendingOut, 'alpha: no fix recorded and no no-fix reason'));

$sized = ['--size', 'S', '--touches', 'src/Pyz/Zed/Demo/Business/DemoWriter.php', '--gain', 'one storage read per request instead of one per item'];
[$setNew] = run_script('check-performance.php', array_merge(['--set', 'alpha-1', '--status', 'pending', '--title', 'Cache the lookup', '--detected', 'src/Pyz/Zed/Demo/Business/DemoWriter.php:8 reads storage per item'], $sized), $perf, $perfState);
[$setNoDetected] = run_script('check-performance.php', array_merge(['--set', 'alpha-2', '--status', 'pending', '--title', 'x'], $sized), $perf, $perfState);
[$setNoPage] = run_script('check-performance.php', array_merge(['--set', 'gamma-1', '--status', 'pending', '--title', 'x', '--detected', 'y'], $sized), $perf, $perfState);
$status = read_json($perfStatusFile);
check('performance --set: a new fix needs title and detected and an existing page; the page becomes derived', $setNew === 0 && $setNoDetected === 2 && $setNoPage === 2 && ($status['pages']['alpha']['status'] ?? '') === 'derived' && count($status['pages']['alpha']['fixes']) === 1);
check('performance --set: size, touches and gain are recorded', ($status['pages']['alpha']['fixes'][0]['size'] ?? '') === 'S' && ($status['pages']['alpha']['fixes'][0]['touches'] ?? []) === ['src/Pyz/Zed/Demo/Business/DemoWriter.php'] && ($status['pages']['alpha']['fixes'][0]['gain'] ?? '') !== '');
[$setNoSize, $setNoSizeOut] = run_script('check-performance.php', ['--set', 'alpha-2', '--status', 'pending', '--title', 'x', '--detected', 'y', '--touches', 'a.php', '--gain', 'g'], $perf, $perfState);
[$setBadSize] = run_script('check-performance.php', ['--set', 'alpha-2', '--status', 'pending', '--title', 'x', '--detected', 'y', '--size', 'XL', '--touches', 'a.php', '--gain', 'g'], $perf, $perfState);
[$setNoGain] = run_script('check-performance.php', ['--set', 'alpha-2', '--status', 'pending', '--title', 'x', '--detected', 'y', '--size', 'M', '--touches', 'a.php'], $perf, $perfState);
[$setNaNoSize] = run_script('check-performance.php', ['--set', 'alpha-2', '--status', 'not-applicable', '--title', 'x', '--detected', 'already in place', '--reason', 'already in place', '--evidence', 'composer.lock'], $perf, $perfState);
check('performance --set: an applicable fix needs a size, touches and gain; not-applicable needs none', $setNoSize === 2 && str_contains($setNoSizeOut, 'no size') && $setBadSize === 2 && $setNoGain === 2 && $setNaNoSize === 0);
[$setNoFiles] = run_script('check-performance.php', ['--set', 'alpha-1', '--status', 'applied', '--evidence', 'pages identical'], $perf, $perfState);
check('performance --set: applied without files is rejected -> exit 2, nothing written', $setNoFiles === 2 && (read_json($perfStatusFile)['pages']['alpha']['fixes'][0]['status'] ?? '') === 'pending');
[$setNoChecked, $setNoCheckedOut] = run_script('check-performance.php', ['--set', 'alpha-1', '--status', 'applied', '--files', 'src/Pyz/Zed/Demo/Business/DemoWriter.php', '--evidence', 'pages identical'], $perf, $perfState);
check('performance --set: applied without the page or flow check that passed is rejected -> exit 2', $setNoChecked === 2 && str_contains($setNoCheckedOut, 'applied without the page or flow check that ran and passed') && (read_json($perfStatusFile)['pages']['alpha']['fixes'][0]['status'] ?? '') === 'pending');
[$setNoReason] = run_script('check-performance.php', ['--set', 'alpha-1', '--status', 'not-applied', '--evidence', 'x'], $perf, $perfState);
check('performance --set: not-applied without a reason -> exit 2', $setNoReason === 2);
[$noFixEmpty] = run_script('check-performance.php', ['--no-fix', 'beta', '--reason', 'operator-only page'], $perf, $perfState);
[$noFixOnDerived] = run_script('check-performance.php', ['--no-fix', 'alpha', '--reason', 'r', '--evidence', 'e'], $perf, $perfState);
check('performance --no-fix: needs reason and evidence, and a page without fixes -> exit 2', $noFixEmpty === 2 && $noFixOnDerived === 2);

[$setM] = run_script('check-performance.php', ['--set', 'beta-2', '--status', 'pending', '--title', 'Product lists from search', '--detected', 'src/Pyz/Client/Catalog reads storage per product', '--size', 'M', '--touches', 'src/Pyz/Client/Catalog/CatalogClient.php,src/Pyz/Yves/CatalogPage/Controller/CatalogController.php', '--gain', 'one search request instead of one storage read per product'], $perf, $perfState);
[$setL] = run_script('check-performance.php', ['--set', 'beta-3', '--status', 'pending', '--title', 'Split the import', '--detected', 'one import step for all stores', '--size', 'L', '--touches', 'data/import/local/full_EU.yml', '--gain', 'shorter import'], $perf, $perfState);
[$applyNoDecision, $applyNoDecisionOut] = run_script('check-performance.php', ['--set', 'beta-2', '--status', 'applied', '--files', 'src/Pyz/Client/Catalog/CatalogClient.php', '--evidence', 'pages identical'], $perf, $perfState);
check('performance --set: an M fix is not applied without the developer decision -> exit 2', $setM === 0 && $setL === 0 && $applyNoDecision === 2 && str_contains($applyNoDecisionOut, 'M fix without the developer decision'));
[$setDeferred] = run_script('check-performance.php', ['--set', 'beta-2', '--status', 'deferred', '--reason', 'later', '--evidence', 'x'], $perf, $perfState);
check('performance --set: deferred is recorded with --decide only -> exit 2', $setDeferred === 2);
[$decisionsCode, $decisionsOut] = run_script('check-performance.php', ['--decisions'], $perf, $perfState);
check('performance --decisions: lists the M and L fixes with size, files and gain, not the S fix', $decisionsCode === 0 && str_contains($decisionsOut, 'beta-2 [M]') && str_contains($decisionsOut, 'beta-3 [L]') && str_contains($decisionsOut, 'CatalogController.php') && str_contains($decisionsOut, 'one search request') && !str_contains($decisionsOut, 'alpha-1'));
[$decideS] = run_script('check-performance.php', ['--decide', 'alpha-1', '--decision', 'apply'], $perf, $perfState);
[$decideNoReason] = run_script('check-performance.php', ['--decide', 'beta-2', '--decision', 'defer'], $perf, $perfState);
[$decideBad] = run_script('check-performance.php', ['--decide', 'beta-2', '--decision', 'later'], $perf, $perfState);
[$decisionNoDecide] = run_script('check-performance.php', ['--decision', 'apply'], $perf, $perfState);
check('performance --decide: rejects an S fix, defer without reason, an unknown decision, --decision alone', $decideS === 2 && $decideNoReason === 2 && $decideBad === 2 && $decisionNoDecide === 2);
[$decideDefer] = run_script('check-performance.php', ['--decide', 'beta-2', '--decision', 'defer', '--reason', 'developer: next release'], $perf, $perfState);
[$decideSkip] = run_script('check-performance.php', ['--decide', 'beta-3', '--decision', 'skip', '--reason', 'developer: import time is acceptable'], $perf, $perfState);
$status = read_json($perfStatusFile);
$betaFixes = array_column($status['pages']['beta']['fixes'] ?? [], null, 'id');
check('performance --decide: defer and skip set deferred and skipped with the developer decision and reason', $decideDefer === 0 && $decideSkip === 0 && ($betaFixes['beta-2']['status'] ?? '') === 'deferred' && ($betaFixes['beta-2']['decision'] ?? '') === 'defer' && ($betaFixes['beta-3']['status'] ?? '') === 'skipped' && ($betaFixes['beta-3']['reason'] ?? '') === 'developer: import time is acceptable');
[$backlogCode, $backlogOut] = run_script('check-performance.php', ['--backlog'], $perf, $perfState);
check('performance --backlog: one table row per deferred fix with size, files and gain', $backlogCode === 0 && str_contains($backlogOut, '| ID | Fix | Size | Files | Expected gain | Reason |') && str_contains($backlogOut, '| `beta-2` | Product lists from search | M | `src/Pyz/Client/Catalog/CatalogClient.php`, `src/Pyz/Yves/CatalogPage/Controller/CatalogController.php` | one search request') && !str_contains($backlogOut, 'beta-3'));

run_script('check-performance.php', ['--set', 'unlinked-2', '--status', 'pending', '--title', 'Batch the writer', '--detected', 'DemoWriter.php:7 query per item', '--size', 'L', '--touches', 'src/Pyz/Zed/Demo/Business/DemoWriter.php', '--gain', 'one query per batch'], $perf, $perfState);
[$decideApply] = run_script('check-performance.php', ['--decide', 'unlinked-2', '--decision', 'apply'], $perf, $perfState);
[$appliedL] = run_script('check-performance.php', ['--set', 'unlinked-2', '--status', 'applied', '--files', 'src/Pyz/Zed/Demo/Business/DemoWriter.php', '--checked', 'cli: demo:write', '--evidence', 'suites green; demo:write exit 0'], $perf, $perfState);
[$decideApplied] = run_script('check-performance.php', ['--decide', 'unlinked-2', '--decision', 'skip', '--reason', 'r'], $perf, $perfState);
check('performance --decide: apply keeps the L fix pending; it is then applied; no decision after applying', $decideApply === 0 && $appliedL === 0 && $decideApplied === 2 && (read_json($perfStatusFile)['pages']['unlinked']['fixes'][0]['decision'] ?? '') === 'apply');

[$initAgain] = run_script('check-performance.php', ['--init', '--docs', $docs], $perf, $perfState);
$status = read_json($perfStatusFile);
check('performance --init: a re-run keeps recorded fixes', $initAgain === 0 && ($status['pages']['alpha']['fixes'][0]['detected'] ?? '') === 'src/Pyz/Zed/Demo/Business/DemoWriter.php:8 reads storage per item');
write_file($guideDir . '/new-page.md', $page('New guideline'));
run_script('check-performance.php', ['--init', '--docs', $docs], $perf, $perfState);
$status = read_json($perfStatusFile);
check('performance --init: a page that appeared is added pending, recorded data kept', isset($status['pages']['new-page']) && $status['pages']['new-page']['status'] === 'pending' && count($status['pages']['alpha']['fixes']) === 2 && count($status['pages']) === 6);

$complete = [
    'alpha-1' => ['status' => 'applied', 'files' => ['src/Pyz/Zed/Demo/Business/DemoWriter.php'], 'checked' => 'storefront-catalog: guest, customer', 'evidence' => 'suites green; pages identical for guest, customer'],
    'beta-1' => ['status' => 'not-applied', 'title' => 'Smaller page size', 'detected' => 'catalog page size above the default', 'size' => 'S', 'touches' => ['config/Shared/config_default.php'], 'gain' => 'smaller search responses', 'reason' => 'proposal: a smaller page size changes what users see', 'evidence' => 'config_default.php:1'],
    'order-page' => ['status' => 'no-fix', 'reason' => 'the page describes a profiling procedure', 'evidence' => 'no project change named on the page'],
    'ram-batch-1' => ['status' => 'not-applicable', 'title' => 'RAM-aware batches', 'detected' => 'no custom publisher', 'reason' => 'operator: memory limit of the workers', 'evidence' => 'no setting in the repository'],
    'unlinked-1' => ['status' => 'reverted', 'title' => 'Index on a filter column', 'detected' => 'filter without index', 'size' => 'S', 'touches' => ['src/Pyz/Zed/Demo/Persistence/Propel/Schema/spy_demo.schema.xml'], 'gain' => 'faster filter query', 'reason' => 'search order changed', 'evidence' => 'positions 3 and 4 swapped'],
    'new-page' => ['status' => 'no-fix', 'reason' => 'already in place', 'evidence' => 'composer.lock: package at the named version'],
];
write_file($perfState . '/import-bad.json', json_encode(['beta-1' => ['status' => 'not-applied', 'title' => 't', 'detected' => 'd', 'size' => 'S', 'touches' => ['a.php'], 'gain' => 'g', 'evidence' => 'x']] + $complete));
[$importBad] = run_script('check-performance.php', ['--import', $perfState . '/import-bad.json'], $perf, $perfState);
check('performance --import: one incomplete entry rejects the whole file -> exit 2', $importBad === 2 && (read_json($perfStatusFile)['pages']['order-page']['status'] ?? '') === 'pending');
write_file($perfState . '/import.json', json_encode($complete));
[$importOk] = run_script('check-performance.php', ['--import', $perfState . '/import.json'], $perf, $perfState);
[$verifyAll, $verifyAllOut] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: every page and fix accounted for -> exit 0; S applied with files is complete', $importOk === 0 && $verifyAll === 0 && str_contains($verifyAllOut, 'OK: every page') && str_contains($verifyAllOut, '1 deferred') && str_contains($verifyAllOut, '1 skipped'));

// applied-unverified: the fix is applied, the check of its page or flow was blocked
$beforeUnverified = (string)file_get_contents($perfStatusFile);
$unverifiedArgs = ['--set', 'alpha-1', '--status', 'applied-unverified', '--files', 'src/Pyz/Zed/Demo/Business/DemoWriter.php', '--evidence', 'verifier: BLOCKED, order list empty'];
[$unverifiedNoReason] = run_script('check-performance.php', array_merge($unverifiedArgs, ['--checked', 'storefront-account: order detail']), $perf, $perfState);
[$unverifiedNoChecked, $unverifiedNoCheckedOut] = run_script('check-performance.php', array_merge($unverifiedArgs, ['--reason', 'blocked: no order in the database']), $perf, $perfState);
[$unverifiedSet] = run_script('check-performance.php', array_merge($unverifiedArgs, ['--checked', 'storefront-account: order detail', '--reason', 'blocked: no order in the database']), $perf, $perfState);
check('performance --set: applied-unverified needs the page or flow and the reason of the blocked check', $unverifiedNoReason === 2 && $unverifiedNoChecked === 2 && str_contains($unverifiedNoCheckedOut, 'page or flow whose check was blocked') && $unverifiedSet === 0);
[$vUnverified, $vUnverifiedOut] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: applied-unverified without the developer decision -> exit 1, listed with its not-proven line', $vUnverified === 1
    && str_contains($vUnverifiedOut, 'UNVERIFIED alpha-1: storefront-account: order detail — blocked: no order in the database')
    && str_contains($vUnverifiedOut, '- not-proven: alpha-1 — performance fix applied, storefront-account: order detail not checked: blocked: no order in the database')
    && str_contains($vUnverifiedOut, "alpha-1: applied-unverified (storefront-account: order detail: blocked: no order in the database) without the developer's decision"));
[$decisionsUnverified, $decisionsUnverifiedOut] = run_script('check-performance.php', ['--decisions'], $perf, $perfState);
check('performance --decisions: lists the applied-unverified fix with its page or flow and reason', $decisionsUnverified === 0 && str_contains($decisionsUnverifiedOut, 'alpha-1 [S] Cache the lookup') && str_contains($decisionsUnverifiedOut, 'not checked: storefront-account: order detail — blocked: no order in the database'));
[$acceptNoReason] = run_script('check-performance.php', ['--decide', 'alpha-1', '--decision', 'accept'], $perf, $perfState);
[$acceptDeferred] = run_script('check-performance.php', ['--decide', 'beta-2', '--decision', 'accept', '--reason', 'r'], $perf, $perfState);
write_file($perfState . '/import-accepted.json', json_encode(['alpha-1' => ['status' => 'applied-unverified', 'files' => ['a.php'], 'checked' => 'p', 'reason' => 'r', 'evidence' => 'e', 'accepted' => 'yes']]));
[$importAccepted] = run_script('check-performance.php', ['--import', $perfState . '/import-accepted.json'], $perf, $perfState);
check('performance --decide accept: needs a reason and an applied-unverified fix; --import takes no accept', $acceptNoReason === 2 && $acceptDeferred === 2 && $importAccepted === 2);
[$accept] = run_script('check-performance.php', ['--decide', 'alpha-1', '--decision', 'accept', '--reason', 'developer: checks it with production data'], $perf, $perfState);
[$vAccepted, $vAcceptedOut] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: an accepted applied-unverified fix -> exit 0, still listed as not proven', $accept === 0 && $vAccepted === 0 && str_contains($vAcceptedOut, 'UNVERIFIED alpha-1') && str_contains($vAcceptedOut, '(accepted: developer: checks it with production data)'));
[$checkedNow] = run_script('check-performance.php', ['--set', 'alpha-1', '--status', 'applied', '--files', 'src/Pyz/Zed/Demo/Business/DemoWriter.php', '--checked', 'storefront-account: order detail', '--evidence', 'order seeded; page identical'], $perf, $perfState);
check('performance --set: a later passed check makes the fix applied and drops the accept', $checkedNow === 0 && !isset(read_json($perfStatusFile)['pages']['alpha']['fixes'][0]['accepted']));
write_file($perfStatusFile, $beforeUnverified);

$fixIndex = static function (array $data, string $slug, string $id): int {
    foreach ($data['pages'][$slug]['fixes'] as $i => $fix) {
        if ($fix['id'] === $id) {
            return $i;
        }
    }

    return -1;
};
$verifyEdited = static function (callable $edit) use ($perfStatusFile, $perf, $perfState): array {
    $original = (string)file_get_contents($perfStatusFile);
    $data = json_decode($original, true);
    $edit($data);
    write_file($perfStatusFile, json_encode($data));
    $result = run_script('check-performance.php', ['--verify'], $perf, $perfState);
    write_file($perfStatusFile, $original);

    return $result;
};
$current = read_json($perfStatusFile);
$beta2 = $fixIndex($current, 'beta', 'beta-2');
$beta3 = $fixIndex($current, 'beta', 'beta-3');
[$vNoSize, $vNoSizeOut] = $verifyEdited(static function (array &$d) { $d['pages']['alpha']['fixes'][0]['size'] = ''; });
check('performance --verify: an applied fix without a size -> exit 1', $vNoSize === 1 && str_contains($vNoSizeOut, 'alpha-1: no size'));
[$vNoDecision, $vNoDecisionOut] = $verifyEdited(static function (array &$d) use ($beta2) { $d['pages']['beta']['fixes'][$beta2] = array_merge($d['pages']['beta']['fixes'][$beta2], ['status' => 'pending', 'decision' => '', 'reason' => '']); });
check('performance --verify: an M fix without the developer decision -> exit 1', $vNoDecision === 1 && str_contains($vNoDecisionOut, 'beta-2: M fix without the developer decision'));
[$vAppliedNoDecision] = $verifyEdited(static function (array &$d) use ($beta3) { $d['pages']['beta']['fixes'][$beta3] = array_merge($d['pages']['beta']['fixes'][$beta3], ['status' => 'applied', 'decision' => '', 'files' => ['a.php'], 'evidence' => 'e']); });
check('performance --verify: an L fix applied without the developer decision -> exit 1', $vAppliedNoDecision === 1);
[$vDeferredNoReason, $vDeferredNoReasonOut] = $verifyEdited(static function (array &$d) use ($beta2) { $d['pages']['beta']['fixes'][$beta2]['reason'] = ''; });
[$vSkippedNoReason, $vSkippedNoReasonOut] = $verifyEdited(static function (array &$d) use ($beta3) { $d['pages']['beta']['fixes'][$beta3]['reason'] = ''; });
check('performance --verify: deferred or skipped without a reason -> exit 1', $vDeferredNoReason === 1 && str_contains($vDeferredNoReasonOut, 'beta-2: deferred without a reason') && $vSkippedNoReason === 1 && str_contains($vSkippedNoReasonOut, 'beta-3: skipped without a reason'));
[$vDeferredS] = $verifyEdited(static function (array &$d) { $d['pages']['alpha']['fixes'][0] = array_merge($d['pages']['alpha']['fixes'][0], ['status' => 'deferred', 'reason' => 'later']); });
check('performance --verify: an S fix deferred without a developer decision -> exit 1', $vDeferredS === 1);

$edited = read_json($perfStatusFile);
$edited['pages']['alpha']['fixes'][0]['files'] = [];
write_file($perfStatusFile, json_encode($edited));
[$verifyNoFiles, $verifyNoFilesOut] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: an applied fix without files -> exit 1', $verifyNoFiles === 1 && str_contains($verifyNoFilesOut, 'alpha-1: applied without the files it touched'));
$edited['pages']['alpha']['fixes'][0]['files'] = ['src/Pyz/Zed/Demo/Business/DemoWriter.php'];
$edited['pages']['order-page']['reason'] = '';
write_file($perfStatusFile, json_encode($edited));
[$verifyNoReason, $verifyNoReasonOut] = run_script('check-performance.php', ['--verify'], $perf, $perfState);
check('performance --verify: a page with no fixes and no no-fix reason -> exit 1', $verifyNoReason === 1 && str_contains($verifyNoReasonOut, 'order-page: no-fix without a reason and evidence'));

write_file($guideDir . '/performance-guidelines.md', (string)file_get_contents($guideDir . '/performance-guidelines.md') . "- [Gone](/docs/dg/dev/guidelines/performance-guidelines/gone.html)\n");
run_script('check-performance.php', ['--init', '--docs', $docs], $perf, $perfState);
$status = read_json($perfStatusFile);
[$setOnMissing] = run_script('check-performance.php', ['--set', 'gone-1', '--status', 'pending', '--title', 'x', '--detected', 'y'], $perf, $perfState);
[$noFixMissing] = run_script('check-performance.php', ['--no-fix', 'gone', '--reason', 'linked page not published', '--evidence', '404'], $perf, $perfState);
check('performance --init: a linked page missing from the copy is listed; it takes no-fix, not fixes', ($status['pages']['gone']['inDocs'] ?? true) === false && $setOnMissing === 2 && $noFixMissing === 0);

$perfOffline = $tmp . '/perf-offline-state';
[$unreachableNoEvidence] = run_script('check-performance.php', ['--unreachable'], $perf, $perfOffline);
[$unreachable] = run_script('check-performance.php', ['--unreachable', '--evidence', 'git clone: could not resolve host'], $perf, $perfOffline);
[$verifyOffline, $verifyOfflineOut] = run_script('check-performance.php', ['--verify'], $perf, $perfOffline);
check('performance --unreachable: needs evidence; --verify then passes and says the phase did not run', $unreachableNoEvidence === 2 && $unreachable === 0 && $verifyOffline === 0 && str_contains($verifyOfflineOut, 'NOT RUN'));
$edited = read_json($perfStatusFile);
$edited['pages']['new-page'] = array_merge($edited['pages']['new-page'], ['status' => 'pending', 'reason' => '', 'evidence' => '']);
write_file($perfStatusFile, json_encode($edited));
run_script('check-performance.php', ['--unreachable', '--evidence', 'curl: 503'], $perf, $perfState);
$status = read_json($perfStatusFile);
check('performance --unreachable: pending pages become not-checked with the reason, recorded pages stay', ($status['pages']['new-page']['status'] ?? '') === 'not-checked' && $status['pages']['new-page']['reason'] === 'docs unreachable' && ($status['pages']['alpha']['status'] ?? '') === 'derived');
run_script('check-performance.php', ['--init', '--docs', $docs], $perf, $perfState);
check('performance --init: with the docs reachable again, not-checked pages are pending', (read_json($perfStatusFile)['pages']['new-page']['status'] ?? '') === 'pending');
[$twoModes] = run_script('check-performance.php', ['--init', '--verify'], $perf, $perfState);
check('performance: two modes in one run -> exit 2', $twoModes === 2);

// --- run-tools and compare-tool-runs ---
$phpstanTable = static fn (array $errors): string => " ------ ------------------------------------------\n  Line   src/Pyz/Zed/Foo/FooFacade.php\n ------ ------------------------------------------\n"
    . implode('', array_map(static fn (array $e): string => sprintf("  %-6d %s\n         🪪  %s\n", $e[0], $e[1], $e[2]), $errors))
    . " ------ ------------------------------------------\n\n [ERROR] Found " . count($errors) . " error" . (count($errors) === 1 ? '' : 's') . "\n";
$phpstanBase = $phpstanTable([[12, 'Call to an undefined method Foo::bar().', 'method.notFound']]);
$phpstanAfter = $phpstanTable([[14, 'Call to an undefined method Foo::bar().', 'method.notFound'], [30, 'Parameter #1 $x of method Foo::baz() expects int, string given.', 'argument.type']]);
$sniffReport = static fn (array $violations): string => implode('', array_map(static fn (array $v): string => "FILE: /data/{$v[0]}\n----------------------------------------------------------------------\nFOUND 1 ERROR AFFECTING 1 LINE\n----------------------------------------------------------------------\n {$v[1]} | ERROR | [x] {$v[2]}\n    |       |     found\n----------------------------------------------------------------------\n", $violations)) . "Time: 1.2 secs; Memory: 20MB\n";
$sniffBase = $sniffReport([['src/Pyz/Zed/Foo/FooFacade.php', 12, 'Expected 1 space after FUNCTION keyword; 0']]);
$sniffAfter = $sniffReport([['src/Pyz/Zed/Foo/FooFacade.php', 13, 'Expected 1 space after FUNCTION keyword; 0'], ['src/Pyz/Zed/Bar/BarFacade.php', 5, 'Missing doc comment']]);
$evaluatorReport = static fn (array $rows): string => "=====================\nPHP VERSION CHECKER\n=====================\n\n+---+---------------------------+---------------+\n| # | Message                   | Target        |\n+---+---------------------------+---------------+\n"
    . implode('', array_map(static fn (int $i, array $r): string => sprintf("| %d | %-25s | %-13s |\n", $i + 1, $r[0], $r[1]), array_keys($rows), $rows))
    . "+---+---------------------------+---------------+\n\nRead more: https://docs.spryker.com/evaluator\n\n=================\nDEAD CODE CHECKER\n=================\n\nNo violations found\n";
$evaluatorBase = $evaluatorReport([['Composer PHP is 8.1', 'composer.json']]);
$evaluatorAfter = $evaluatorReport([['Composer PHP is 8.1', 'composer.json'], ['Deploy PHP is 8.0', 'deploy.yml']]);
$codeceptRun = static fn (string $barMark, int $failures): string => "Codeception PHP Testing Framework v5.1.2\n[PyzTest\\Zed\\Foo]: tests from /data/tests/PyzTest/Zed/Foo\n\n\e[1mBusiness Tests (3) ------------------------------\e[22m\n"
    . "- FooFacadeTest: Calculates price\r\e[32m✔\e[39m FooFacadeTest: Calculates price (0.01s)\r\n\e[31m✖\e[39m FooFacadeTest: Rounds tax (0.02s)\r\nS FooFacadeTest: Needs search\r\n------------------------------\n"
    . "[PyzTest\\Zed\\Bar]: tests from /data/tests/PyzTest/Zed/Bar\n\nBusiness Tests (1) ------\n$barMark BarFacadeTest: Reads bar (0.01s)\n------\nTime: 00:01.234, Memory: 40.00 MB\n\n"
    . "There " . ($failures === 1 ? 'was 1 failure' : "were $failures failures") . ":\n1) FooFacadeTest: Rounds tax\n Test  tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php:testRoundsTax\n" . ($failures > 1 ? "2) BarFacadeTest: Reads bar\n" : '')
    . "\nFAILURES!\nTests: 4, Assertions: 5, Failures: $failures, Skipped: 1.\n";
$codeceptBase = $codeceptRun('✔', 1);
$codeceptAfter = $codeceptRun('✖', 2);

check('tool output: PHPStan errors by file and message, line number and identifier left out', to_phpstan_errors($phpstanBase) === ['src/Pyz/Zed/Foo/FooFacade.php: Call to an undefined method Foo::bar().']);
check('tool output: sniffer violations with wrapped message, line number left out', to_sniff_violations($sniffBase) === ['/data/src/Pyz/Zed/Foo/FooFacade.php: ERROR Expected 1 space after FUNCTION keyword; 0 found']);
check('tool output: evaluator violation rows per checker; a checker without violations adds none', to_evaluator_findings($evaluatorBase) === ['PHP VERSION CHECKER: Composer PHP is 8.1 (composer.json)']);
$suites = to_codecept_suites(to_plain_text($codeceptBase));
check('tool output: codecept tests per suite from the result lines, include namespace in the suite name', array_keys($suites) === ['PyzTest\\Zed\\Foo Business', 'PyzTest\\Zed\\Bar Business'] && $suites['PyzTest\\Zed\\Foo Business']['failed'] === ['FooFacadeTest: Rounds tax'] && count($suites['PyzTest\\Zed\\Foo Business']['skipped']) === 1 && $suites['PyzTest\\Zed\\Bar Business']['passed'] === ['BarFacadeTest: Reads bar']);
check('tool output: pseudo-terminal line ends (CR LF) keep the evaluator and sniffer tables readable', to_evaluator_findings(str_replace("\n", "\r\n", $evaluatorBase)) === to_evaluator_findings($evaluatorBase) && to_sniff_violations(to_plain_text(str_replace("\n", "\r\n", $sniffBase))) === to_sniff_violations($sniffBase));
check('tool output: codecept counts from the summary line when there are no result lines', to_codecept_counts("Tests: 10, Assertions: 20, Errors: 1, Failures: 2, Skipped: 3.\n") === ['tests' => 10, 'passed' => 4, 'failed' => 3, 'skipped' => 3]);
$dockerDown = "Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?\n";
check('tool output: sniffer or evaluator without a result line and exit not 0 -> no result (docker daemon down)', to_result_problem('sniff', $dockerDown, 1) !== null && to_result_problem('evaluator', $dockerDown, 1) !== null);
check('tool output: sniffer or evaluator without a result line and exit not 0 -> no result (Killed)', str_contains((string)to_result_problem('sniff', "Killed\n", 137), 'exit 137: the tool stopped before its end (Killed)') && to_result_problem('evaluator', "Killed\n", 137) !== null);
check('tool output: sniffer without a result line and exit 0 -> result', to_result_problem('sniff', "nothing to report\n", 0) === null);
check('tool output: the exit code of a log is read from its last line', to_log_exit_code("x\nexit 137\n") === 137 && to_log_exit_code("x\n") === null && to_strip_exit("exit 0\n") === '');
check('baselines content: a sniffer or evaluator log that crashed -> no result', bl_content_problem('sniff-baseline.txt', "Killed\nexit 137\n") !== null && bl_content_problem('evaluator-baseline.txt', $dockerDown . "exit 1\n") !== null);
check('baselines content: a log with only `exit 0` -> empty', bl_content_problem('sniff-baseline.txt', "exit 0\n") === 'empty' && bl_content_problem('evaluator-baseline.txt', "exit 0\n") === 'empty');
check('run-tools: an evaluator that was killed did not run', rt_result('evaluator', "Killed\nexit 137\n", 137)['ran'] === false && rt_result('sniffer', $dockerDown . "exit 1\n", 1)['ran'] === false);
check('tool output: PHPStan findings keep line and identifier for printing', array_column(to_phpstan_findings($phpstanAfter), 'text') === ['src/Pyz/Zed/Foo/FooFacade.php:14: Call to an undefined method Foo::bar(). [method.notFound]', 'src/Pyz/Zed/Foo/FooFacade.php:30: Parameter #1 $x of method Foo::baz() expects int, string given. [argument.type]']);
check('run-tools: macOS and Linux pseudo-terminal wrappers', rt_wrap(['docker/sdk', 'cli', 'x y'], 'Darwin') === ['script', '-q', '/dev/null', 'docker/sdk', 'cli', 'x y'] && rt_wrap(['docker/sdk', 'cli', 'x y'], 'Linux') === ['script', '-q', '-e', '-c', "'docker/sdk' 'cli' 'x y'", '/dev/null']);
check('run-tools: log names keep the names the gates read', rt_log_name('phpstan', 'baseline') === 'phpstan-baseline-run.txt' && rt_log_name('sniffer', 'post-tooling') === 'sniff-post-tooling.txt' && rt_log_name('tests', 'final') === 'codecept-final.txt' && rt_log_name('tests', 'after') === 'codecept-after.txt');
check('run-tools: phpstan command keeps the memory limit and the analysed paths', rt_tool_command('phpstan', ['sniffer' => 'x', 'codeceptOptions' => ''], '') === ['docker/sdk', 'cli', 'php', '-d', 'memory_limit=2048M', 'vendor/bin/phpstan', 'analyze', '-c', 'phpstan.neon', 'src/', '-l', '6']);

$runner = $tmp . '/runner';
$runnerState = $runner . '/.state';
$stub = $tmp . '/stub';
write_file($runner . '/composer.json', "{}\n");
mkdir($runner . '/src/Pyz', 0777, true);
mkdir($runner . '/vendor/spryker/development', 0777, true);
write_file($runner . '/docker/sdk', "#!/bin/sh\necho \"\$* ENV=\${SPRYKER_TESTING_ENABLED:-}\" >> \"\$STUB_DIR/calls.log\"\ncase \"\$*\" in\n  *phpstan*) key=phpstan;;\n  *code:sniff:style*|*phpcs*) key=sniffer;;\n  *evaluator*) key=evaluator;;\n  *'codecept build'*) key=build;;\n  *) key=tests;;\nesac\ncat \"\$STUB_DIR/\$key.out\" 2>/dev/null\nexit \$(cat \"\$STUB_DIR/\$key.exit\" 2>/dev/null || echo 0)\n");
chmod($runner . '/docker/sdk', 0755);
$stubOutput = static function (string $key, string $output, int $exit) use ($stub): void {
    write_file("$stub/$key.out", $output);
    write_file("$stub/$key.exit", (string)$exit);
};
$stubOutput('phpstan', " [OK] No errors\n", 0);
$stubOutput('sniffer', $sniffBase, 1);
$stubOutput('evaluator', "Error response from daemon: container cli is not running\n", 1);
$stubOutput('build', "Building Actor classes for suites: Business\n", 0);
$stubOutput('tests', $codeceptBase, 0);
$stubEnv = ['STUB_DIR' => $stub];
[$rtCode, $rtOut] = run_script('run-tools.php', ['baseline', 'phpstan', 'sniffer', 'evaluator', 'codecept-build', 'tests', '--tests-args=--no-exit', '--env', 'SPRYKER_TESTING_ENABLED=1'], $runner, $runnerState, $stubEnv);
$rtLines = explode("\n", trim($rtOut));
check('run-tools: exit 1 when a tool did not run', $rtCode === 1);
check('run-tools: codecept-build runs first, the other tools in the order given', str_starts_with($rtLines[0] ?? '', 'codecept-build') && str_starts_with($rtLines[1] ?? '', 'phpstan') && str_starts_with($rtLines[4] ?? '', 'tests'));
check('run-tools: a passing tool -> one line with exit code, result and log file', str_contains($rtLines[1] ?? '', 'phpstan') && str_contains($rtLines[1], 'exit 0') && str_contains($rtLines[1], '0 error(s)') && str_contains($rtLines[1], '.state/phpstan-baseline-run.txt'));
check('run-tools: a failing tool -> its finding count', str_contains($rtLines[2] ?? '', 'exit 1') && str_contains($rtLines[2], '1 violation(s)') && str_contains($rtLines[2], 'sniff-baseline.txt'));
check('run-tools: a tool that did not start -> "did not run" with the reason, no result', str_contains($rtLines[3] ?? '', 'did not run: Error response from daemon') && !str_contains($rtLines[3], 'finding'));
check('run-tools: a baseline suite with more than 10 % red tests -> a "no signal" line after the tests', str_starts_with($rtLines[5] ?? '', 'no signal') && str_contains($rtLines[5], 'PyzTest\\Zed\\Foo Business (1 of 2 red)') && !str_contains($rtLines[5], 'Bar Business'));
check('run-tools: red tests -> passed, failed and skipped, failing suite named', str_contains($rtLines[4] ?? '', '4 tests in 2 suite(s): 2 passed, 1 failed, 1 skipped') && str_contains($rtLines[4], 'PyzTest\\Zed\\Foo Business (1)'));
check('run-tools: no raw tool output on stdout', !str_contains($rtOut, 'Expected 1 space') && !str_contains($rtOut, 'Rounds tax'));
check('run-tools: full output in the log, ending with the exit code', str_contains((string)file_get_contents($runnerState . '/sniff-baseline.txt'), 'Expected 1 space') && preg_match('/exit 1\n$/', (string)file_get_contents($runnerState . '/sniff-baseline.txt')) === 1);
check('run-tools: check-baselines accepts the logs of tools that ran and rejects the one that did not', bl_content_problem('phpstan-baseline-run.txt', (string)file_get_contents($runnerState . '/phpstan-baseline-run.txt')) === null && bl_content_problem('codecept-baseline.txt', (string)file_get_contents($runnerState . '/codecept-baseline.txt')) === null && bl_content_problem('evaluator-baseline.txt', (string)file_get_contents($runnerState . '/evaluator-baseline.txt')) !== null);
$pinned = read_json($runnerState . '/tool-invocation.json');
check('run-tools: the baseline pins the sniffer it detected and the environment', ($pinned['sniffer'] ?? '') === 'vendor/bin/console code:sniff:style' && str_starts_with((string)($pinned['snifferSource'] ?? ''), 'detected') && ($pinned['env'] ?? []) === ['SPRYKER_TESTING_ENABLED' => '1']);
check('run-tools: tests run with the environment and the tests arguments', str_contains((string)file_get_contents($stub . '/calls.log'), 'testing codecept run --no-exit ENV=1'));
check('run-tools: the failing tests of the run in a small file, grouped by suite', (string)@file_get_contents($runnerState . '/failing-tests-baseline.txt') === "PyzTest\\Zed\\Foo Business\n  FooFacadeTest: Rounds tax\n");
check('run-tools: tool-runs JSON holds the tests per suite', (read_json($runnerState . '/tool-runs-baseline.json')['tools']['tests']['suites']['PyzTest\\Zed\\Bar Business']['passed'] ?? 0) === 1);
@unlink($stub . '/calls.log');
[$rtFinal, $rtFinalOut] = run_script('run-tools.php', ['final', 'codecept-build', 'tests'], $runner, $runnerState, $stubEnv);
check('run-tools: a later run uses the pinned environment without --env', $rtFinal === 0 && str_contains((string)file_get_contents($stub . '/calls.log'), 'testing codecept run ENV=1') && is_file($runnerState . '/codecept-final.txt'));
[$rtOtherEnv] = run_script('run-tools.php', ['final', 'tests', '--env', 'SPRYKER_TESTING_ENABLED=0'], $runner, $runnerState, $stubEnv);
[$rtOtherSniffer] = run_script('run-tools.php', ['final', 'sniffer', '--sniffer', 'vendor/bin/phpcs'], $runner, $runnerState, $stubEnv);
check('run-tools: an environment or sniffer that differs from the pin -> exit 2', $rtOtherEnv === 2 && $rtOtherSniffer === 2);
[$rtNoPin, $rtNoPinOut] = run_script('run-tools.php', ['after', 'phpstan'], $runner, $tmp . '/runner-after', $stubEnv);
[$rtPinDir] = run_script('run-tools.php', ['after', 'phpstan', '--pin-dir', $runnerState], $runner, $tmp . '/runner-after', $stubEnv);
check('run-tools: no pinned invocation -> exit 2; --pin-dir reads the baseline pin', $rtNoPin === 2 && str_contains($rtNoPinOut, 'No pinned invocation') && $rtPinDir === 0 && is_file($tmp . '/runner-after/phpstan-after.txt'));
[$rtBadTool] = run_script('run-tools.php', ['baseline', 'psalm'], $runner, $runnerState, $stubEnv);
check('run-tools: unknown tool -> exit 2', $rtBadTool === 2);
$phpstanBaselineLog = (string)file_get_contents($runnerState . '/phpstan-baseline-run.txt');
[$rtBaselineDash, $rtBaselineDashOut] = run_script('run-tools.php', ['baseline-run', 'phpstan'], $runner, $runnerState, $stubEnv);
check('run-tools: a run name that starts with baseline- -> exit 2, the baseline log is kept', $rtBaselineDash === 2 && str_contains($rtBaselineDashOut, 'baseline-') && (string)file_get_contents($runnerState . '/phpstan-baseline-run.txt') === $phpstanBaselineLog && !is_file($runnerState . '/tool-runs-baseline-run.json'));
rename($runner . '/docker/sdk', $runner . '/docker/sdk.off');
[$rtNoSdk, $rtNoSdkOut] = run_script('run-tools.php', ['detect', 'phpstan'], $runner, $runnerState, $stubEnv);
rename($runner . '/docker/sdk.off', $runner . '/docker/sdk');
check('run-tools: docker/sdk missing -> did not run, exit 1', $rtNoSdk === 1 && str_contains($rtNoSdkOut, 'did not run'));
check('run-tools: tool-runs JSON names the failing tests per suite', (read_json($runnerState . '/tool-runs-baseline.json')['tools']['tests']['failedTests'] ?? null) === ['PyzTest\\Zed\\Foo Business' => ['FooFacadeTest: Rounds tax']]);
check('run-tools: tool-runs JSON keeps the tools of an earlier call of the same run', array_keys(read_json($runnerState . '/tool-runs-final.json')['tools'] ?? []) === ['codecept-build', 'tests']);

// A second baseline run: refused while the baseline log holds a result, with or without a commit or base-ref.
$baselineBefore = (string)file_get_contents($runnerState . '/phpstan-baseline-run.txt');
[$rtAgain, $rtAgainOut] = run_script('run-tools.php', ['baseline', 'phpstan'], $runner, $runnerState, $stubEnv);
check('run-tools: a baseline run over a baseline log with a result -> exit 2, the log stays', $rtAgain === 2 && str_contains($rtAgainOut, 'These baseline logs hold a result: phpstan-baseline-run.txt') && str_contains($rtAgainOut, '--force') && (string)file_get_contents($runnerState . '/phpstan-baseline-run.txt') === $baselineBefore);
[$rtForced] = run_script('run-tools.php', ['baseline', 'phpstan', '--force'], $runner, $runnerState, $stubEnv);
check('run-tools: --force replaces the baseline', $rtForced === 0);
write_file($runnerState . '/evaluator-baseline.txt', "Error response from daemon: container cli is not running\nexit 1\n");
[$rtNoResult] = run_script('run-tools.php', ['baseline', 'evaluator'], $runner, $runnerState, $stubEnv);
check('run-tools: a baseline log without a result is replaced without --force', $rtNoResult !== 2);
$pinBefore = (string)file_get_contents($runnerState . '/tool-invocation.json');
[$rtRepin, $rtRepinOut] = run_script('run-tools.php', ['baseline', 'codecept-build', '--sniffer', 'vendor/bin/phpcs', '--env', 'SPRYKER_TESTING_ENABLED=0'], $runner, $runnerState, $stubEnv);
check('run-tools: a baseline run with a sniffer or environment that differs from the pin -> exit 2, the pin stays', $rtRepin === 2 && str_contains($rtRepinOut, '--force') && (string)file_get_contents($runnerState . '/tool-invocation.json') === $pinBefore);

// A tool's earlier log and record are removed before it starts.
$stale = $tmp . '/runner-stale';
$staleState = $stale . '/.state';
write_file($stale . '/composer.json', "{}\n");
mkdir($stale . '/src/Pyz', 0777, true);
write_file($stale . '/docker/sdk', "#!/bin/sh\nls \"\$SPRYKER_UPGRADE_STATE_DIR\" > \"\$STUB_DIR/stale-ls.log\"\ncat \"\$SPRYKER_UPGRADE_STATE_DIR/tool-runs-final.json\" >> \"\$STUB_DIR/stale-ls.log\" 2>/dev/null\ncat \"\$STUB_DIR/tests.out\"\n");
chmod($stale . '/docker/sdk', 0755);
write_file($staleState . '/codecept-final.txt', "OK (99 tests, 99 assertions)\nexit 0\n");
write_file($staleState . '/failing-tests-final.txt', "Old Suite\n  OldTest: old\n");
write_file($staleState . '/tool-runs-final.json', json_encode(['run' => 'final', 'tools' => ['tests' => ['result' => 'old'], 'phpstan' => ['result' => 'kept']]]));
[$rtStale] = run_script('run-tools.php', ['final', 'tests', '--pin-dir', $runnerState], $stale, $staleState, $stubEnv);
$staleSeen = (string)file_get_contents($stub . '/stale-ls.log');
check('run-tools: while a tool runs, its log of an earlier run is gone', $rtStale === 0 && preg_match('/^(codecept-final|failing-tests-final)\.txt$/m', $staleSeen) === 0);
check('run-tools: while a tool runs, its record of an earlier run is gone, other records stay', !str_contains($staleSeen, '"old"') && str_contains($staleSeen, '"kept"'));

// Several test configurations: one `codecept run` per --codecept-options, one log.
$multi = $tmp . '/runner-multi';
$multiState = $multi . '/.state';
write_file($multi . '/composer.json', "{}\n");
mkdir($multi . '/src/Pyz', 0777, true);
write_file($multi . '/docker/sdk', "#!/bin/sh\necho \"\$*\" >> \"\$STUB_DIR/multi-calls.log\"\ncase \"\$*\" in\n  *codeception.api.yml*) key=tests-api;;\n  *codeception.broken.yml*) key=tests-broken;;\n  *) key=tests;;\nesac\ncat \"\$STUB_DIR/\$key.out\" 2>/dev/null\nexit \$(cat \"\$STUB_DIR/\$key.exit\" 2>/dev/null || echo 0)\n");
chmod($multi . '/docker/sdk', 0755);
$stubOutput('tests-api', "Codeception PHP Testing Framework v5.1.2\n\nApi Tests (2) ------\n✔ OrdersCest: Reads orders (0.01s)\nE OrdersCest: Creates order (0.01s)\n------\nTime: 00:01.000, Memory: 40.00 MB\n\nERRORS!\nTests: 2, Assertions: 2, Errors: 1.\n", 1);
$stubOutput('tests-broken', "Error response from daemon: container testing is not running\n", 1);
[$rtMulti, $rtMultiOut] = run_script('run-tools.php', ['baseline', 'tests', '--force', '--tests-args=--no-exit', '--codecept-options', '-c codeception.functional.yml', '--codecept-options', '-c codeception.api.yml'], $multi, $multiState, $stubEnv);
$multiLog = (string)file_get_contents($multiState . '/codecept-baseline.txt');
$multiCalls = (string)file_get_contents($stub . '/multi-calls.log');
check('run-tools: one codecept run per configuration, in the order given, with the tests arguments', $rtMulti === 0 && strpos($multiCalls, 'codecept run -c codeception.functional.yml --no-exit') !== false && strpos($multiCalls, 'codecept run -c codeception.api.yml --no-exit') > strpos($multiCalls, 'codeception.functional.yml'));
check('run-tools: the configurations share one log that ends with the highest exit code', substr_count($multiLog, '==> docker/sdk testing codecept run') === 2 && str_contains($multiLog, 'Rounds tax') && str_contains($multiLog, 'Creates order') && preg_match('/\nexit 1\n$/', $multiLog) === 1);
check('run-tools: the result adds up the configurations', str_contains($rtMultiOut, '6 tests in 3 suite(s): 3 passed, 2 failed, 1 skipped'));
check('run-tools: a suite of a later configuration does not take the namespace of the one before', array_key_exists('Api', read_json($multiState . '/tool-runs-baseline.json')['tools']['tests']['suites'] ?? []));
check('run-tools: check-baselines accepts the combined log', bl_content_problem('codecept-baseline.txt', $multiLog) === null);
check('run-tools: the pin holds the options of each configuration', (read_json($multiState . '/tool-invocation.json')['codeceptOptions'] ?? null) === ['-c codeception.functional.yml', '-c codeception.api.yml']);
@unlink($stub . '/multi-calls.log');
[$rtMultiLater] = run_script('run-tools.php', ['final', 'tests'], $multi, $multiState, $stubEnv);
check('run-tools: a later run uses every pinned configuration', $rtMultiLater === 0 && substr_count((string)file_get_contents($stub . '/multi-calls.log'), 'codecept run -c ') === 2);
[$rtMultiOther] = run_script('run-tools.php', ['final', 'tests', '--codecept-options', '-c codeception.api.yml'], $multi, $multiState, $stubEnv);
check('run-tools: configurations that differ from the pin -> exit 2', $rtMultiOther === 2);
[$rtMultiBroken, $rtMultiBrokenOut] = run_script('run-tools.php', ['baseline', 'tests', '--force', '--codecept-options', '-c codeception.functional.yml', '--codecept-options', '-c codeception.broken.yml'], $multi, $multiState, $stubEnv);
check('run-tools: a configuration that did not start -> tests did not run, named with the reason', $rtMultiBroken === 1 && str_contains($rtMultiBrokenOut, 'did not run: codecept run -c codeception.broken.yml: Error response from daemon'));
$oneFileTwoRuns = to_codecept_suites(to_plain_text($codeceptBase . "Codeception PHP Testing Framework v5.1.2\n\nApi Tests (1) ------\n✔ OrdersCest: Reads orders (0.01s)\n------\nTime: 00:01.000, Memory: 40.00 MB\n\nOK (1 test, 1 assertion)\n"));
check('tool output: a second codecept run in one file starts without an include namespace', array_keys($oneFileTwoRuns) === ['PyzTest\\Zed\\Foo Business', 'PyzTest\\Zed\\Bar Business', 'Api']);

$cmp = $tmp . '/compare';
$cmpState = $cmp . '/.state';
write_file($cmp . '/composer.json', "{}\n");
mkdir($cmp . '/src/Pyz', 0777, true);
$baselines = ['phpstan-baseline-run.txt' => $phpstanBase, 'sniff-baseline.txt' => $sniffBase, 'evaluator-baseline.txt' => $evaluatorBase, 'codecept-baseline.txt' => $codeceptBase];
foreach ($baselines as $name => $contents) {
    write_file("$cmpState/$name", $contents . "exit 0\n");
}
$writeRun = static function (string $run, array $logs) use ($cmpState): void {
    foreach ($logs as $tool => $contents) {
        write_file($cmpState . '/' . rt_log_name($tool, $run), $contents . "exit 1\n");
    }
};
// Feature install: run logs in the state directory, baseline files in --baseline-dir.
$fiState = $tmp . '/fi-state';
write_file("$fiState/baseline/phpstan-baseline-run.txt", $phpstanBase . "exit 1\n");
write_file("$fiState/baseline/sniff-baseline.txt", $sniffBase . "exit 1\n");
write_file("$fiState/baseline/codecept-baseline.txt", $codeceptBase . "exit 1\n");
write_file("$fiState/after/phpstan-after.txt", $phpstanAfter . "exit 1\n");
write_file("$fiState/after/sniff-after.txt", $sniffBase . "exit 1\n");
write_file("$fiState/after/codecept-after.txt", $codeceptBase . "exit 1\n");
[$ctFi, $ctFiOut] = run_script('compare-tool-runs.php', ['after', '--baseline-dir', "$fiState/baseline"], $cmp, "$fiState/after");
check('compare --baseline-dir: baselines from the directory, logs from the state directory, new findings listed', $ctFi === 1 && preg_match('/^phpstan\s+REGRESSION .*phpstan-baseline-run\.txt/m', $ctFiOut) === 1 && str_contains($ctFiOut, 'FooFacade.php:30: Parameter #1') && preg_match('/^sniffer\s+ok/m', $ctFiOut) === 1 && preg_match('/^tests\s+ok/m', $ctFiOut) === 1);
[$ctFiNoDir] = run_script('compare-tool-runs.php', ['after'], $cmp, "$fiState/after");
[$ctFiBadDir] = run_script('compare-tool-runs.php', ['after', '--baseline-dir', "$fiState/missing"], $cmp, "$fiState/after");
check('compare --baseline-dir: without it no baseline -> exit 2; a directory that does not exist -> exit 2', $ctFiNoDir === 2 && $ctFiBadDir === 2);
$writeRun('verify', ['phpstan' => $phpstanBase, 'sniffer' => $sniffBase, 'evaluator' => $evaluatorBase, 'tests' => $codeceptBase]);
[$ctSame, $ctSameOut] = run_script('compare-tool-runs.php', ['verify'], $cmp, $cmpState);
check('compare: a baseline with red tests and the same result -> exit 0, every tool ok', $ctSame === 0 && substr_count($ctSameOut, ' ok ') === 4 && !str_contains($ctSameOut, '  + '));
$writeRun('final', ['phpstan' => $phpstanAfter, 'sniffer' => $sniffAfter, 'evaluator' => $evaluatorAfter, 'tests' => $codeceptAfter]);
[$ctReg, $ctRegOut] = run_script('compare-tool-runs.php', ['final'], $cmp, $cmpState);
check('compare: regressions -> exit 1', $ctReg === 1);
check('compare: new PHPStan error only, the moved line of the old one is not new', str_contains($ctRegOut, '+ src/Pyz/Zed/Foo/FooFacade.php:30: Parameter #1 $x') && !str_contains($ctRegOut, 'Call to an undefined'));
check('compare: a new PHPStan error is printed with its line and identifier from the run', str_contains($ctRegOut, "+ src/Pyz/Zed/Foo/FooFacade.php:30: Parameter #1 \$x of method Foo::baz() expects int, string given. [argument.type]\n"));
check('compare: new sniffer violation only, with its line', str_contains($ctRegOut, '+ /data/src/Pyz/Zed/Bar/BarFacade.php:5: ERROR Missing doc comment') && substr_count($ctRegOut, 'Expected 1 space') === 0);
check('compare: new evaluator finding only', str_contains($ctRegOut, '+ PHP VERSION CHECKER: Deploy PHP is 8.0 (deploy.yml)') && !str_contains($ctRegOut, 'Composer PHP is 8.1'));
check('compare: a test that passed before and fails now, with its suite; the test red in the baseline is not listed', str_contains($ctRegOut, '+ PyzTest\\Zed\\Bar Business: BarFacadeTest: Reads bar') && !str_contains($ctRegOut, 'Rounds tax'));
check('compare: one verdict line per tool, no report path', preg_match_all('/^(phpstan|sniffer|evaluator|tests)\s+REGRESSION/m', $ctRegOut) === 4 && !str_contains($ctRegOut, 'tool-comparison-final.json'));
check('compare: the report holds the full lists', count(read_json($cmpState . '/tool-comparison-final.json')['tools']['phpstan']['new'] ?? []) === 1);
$ctReport = read_json($cmpState . '/tool-comparison-final.json')['tools'] ?? [];
check('compare: the report keeps line and identifier of a new finding', ($ctReport['phpstan']['newFindings'][0]['line'] ?? null) === 30 && ($ctReport['phpstan']['newFindings'][0]['identifier'] ?? null) === 'argument.type' && ($ctReport['sniffer']['newFindings'][0]['line'] ?? null) === 5);
check('compare: the tests verdict line holds the baseline totals', str_contains($ctRegOut, '4 tests, 2 failed, 1 skipped; baseline 4 tests, 1 failed, 1 skipped (codecept-baseline.txt)'));
[$ctLimit, $ctLimitOut] = run_script('compare-tool-runs.php', ['final', 'sniffer', '--limit', '0'], $cmp, $cmpState);
check('compare: --limit caps the listed findings and names the rerun with a higher limit', $ctLimit === 1 && str_contains($ctLimitOut, '(1 more: compare-tool-runs.php final sniffer --limit 1)') && !str_contains($ctLimitOut, '  + '));
write_file($cmpState . '/phpstan-post-tooling.txt', $phpstanAfter . "exit 1\n");
[$ctPost, $ctPostOut] = run_script('compare-tool-runs.php', ['final', 'phpstan'], $cmp, $cmpState);
[$ctPhase0] = run_script('compare-tool-runs.php', ['final', 'phpstan', '--baseline', 'phase0'], $cmp, $cmpState);
check('compare: the post-tooling file is the baseline when it exists; --baseline phase0 overrides', $ctPost === 0 && str_contains($ctPostOut, 'phpstan-post-tooling.txt') && $ctPhase0 === 1);
[$ctPostRun, $ctPostRunOut] = run_script('compare-tool-runs.php', ['post-tooling', 'phpstan'], $cmp, $cmpState);
check('compare: the post-tooling run is compared with the Phase 0 file', $ctPostRun === 1 && str_contains($ctPostRunOut, 'phpstan-baseline-run.txt'));
unlink($cmpState . '/evaluator-baseline.txt');
[$ctNoBase, $ctNoBaseOut] = run_script('compare-tool-runs.php', ['final'], $cmp, $cmpState);
check('compare: a missing baseline -> exit 2, named', $ctNoBase === 2 && str_contains($ctNoBaseOut, 'evaluator: no baseline'));
write_file($cmpState . '/evaluator-baseline.txt', "Could not open input file: vendor/bin/evaluator\nexit 1\n");
[$ctBadBase] = run_script('compare-tool-runs.php', ['final', 'evaluator'], $cmp, $cmpState);
check('compare: a baseline without a result -> exit 2', $ctBadBase === 2);
$writeRun('detect', ['phpstan' => "Error response from daemon: container cli is not running\n"]);
[$ctNoResult, $ctNoResultOut] = run_script('compare-tool-runs.php', ['detect'], $cmp, $cmpState);
check('compare: a run without a result -> NO RESULT, exit 1', $ctNoResult === 1 && str_contains($ctNoResultOut, 'NO RESULT'));
$writeRun('crash', ['sniffer' => "Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?\n"]);
[$ctCrash, $ctCrashOut] = run_script('compare-tool-runs.php', ['crash', 'sniffer'], $cmp, $cmpState);
check('compare: a sniffer that crashed with exit 1 and no result line -> NO RESULT, exit 1', $ctCrash === 1 && preg_match('/^sniffer\s+NO RESULT .*exit 1/m', $ctCrashOut) === 1);
write_file($cmpState . '/codecept-cut.txt', $codeceptBase);
[$ctCut, $ctCutOut] = run_script('compare-tool-runs.php', ['cut', 'tests'], $cmp, $cmpState);
check('compare: a log whose last line is not `exit <code>` -> NO RESULT, exit 1', $ctCut === 1 && str_contains($ctCutOut, 'NO RESULT') && str_contains($ctCutOut, 'not `exit <code>`'));
// A tool that stopped before its end (exit code outside its set) has no result, whatever its log holds.
write_file($cmpState . '/evaluator-baseline.txt', $evaluatorBase . "exit 0\n");
$sniffKilled = "........ 60 / 120 (50%)\nKilled\nexit 137\n";
write_file($cmpState . '/sniff-k1.txt', $sniffKilled);
write_file($cmpState . '/evaluator-k1.txt', "====================\nKilled\nexit 137\n");
write_file($cmpState . '/phpstan-k1.txt', $phpstanAfter . "PHP Fatal error:  Allowed memory size exhausted\nexit 255\n");
[$ctK1Sniff, $ctK1SniffOut] = run_script('compare-tool-runs.php', ['k1', 'sniffer'], $cmp, $cmpState);
check('compare: a sniffer killed after a progress line -> NO RESULT, exit 1', $ctK1Sniff === 1 && preg_match('/^sniffer\s+NO RESULT .*exit 137: the tool stopped before its end \(Killed\)/m', $ctK1SniffOut) === 1);
[$ctK1Eval, $ctK1EvalOut] = run_script('compare-tool-runs.php', ['k1', 'evaluator'], $cmp, $cmpState);
check('compare: an evaluator killed after a separator line -> NO RESULT, exit 1', $ctK1Eval === 1 && preg_match('/^evaluator\s+NO RESULT .*exit 137: the tool stopped before its end/m', $ctK1EvalOut) === 1);
[$ctK1Stan, $ctK1StanOut] = run_script('compare-tool-runs.php', ['k1', 'phpstan'], $cmp, $cmpState);
check('compare: PHPStan with "Found N errors" and exit 255 -> NO RESULT, exit 1', $ctK1Stan === 1 && preg_match('/^phpstan\s+NO RESULT .*exit 255: the tool stopped before its end/m', $ctK1StanOut) === 1);
$killedBaselineState = $tmp . '/killed-baseline-state';
write_file($killedBaselineState . '/sniff-baseline.txt', $sniffKilled);
[$blKilled, $blKilledOut] = run_script('check-baselines.php', [], $cmp, $killedBaselineState);
check('baselines: a killed sniffer log -> NO RESULT, exit 1', $blKilled === 1 && preg_match('/NO RESULT\s+sniff-baseline\.txt\s+exit 137: the tool stopped before its end/', $blKilledOut) === 1);
check('tool output: findings with a normal exit code -> result', to_result_problem('sniff', "FILE: src/Pyz/X.php\nFOUND 2 ERRORS AFFECTING 2 LINES\n", 2) === null
    && to_result_problem('sniff', "Finished 1/1 Pyz (level 1)\nFAIL\n", 3) === null
    && to_result_problem('evaluator', "Read more: https://docs.spryker.com\n", 1) === null
    && to_phpstan_count($phpstanAfter . "exit 1\n") === 2);
check('tool output: a code:sniff:style progress line without its end -> no result', to_result_problem('sniff', "Finished 1/2 Pyz (level 1)\nOK\n", 1) !== null);
$codeceptDropped = str_replace(["\e[32m✔\e[39m FooFacadeTest: Calculates price", "Business Tests (1) ------\n✔ BarFacadeTest: Reads bar (0.01s)\n"], ['S FooFacadeTest: Calculates price', "Business Tests (0) ------\n"], $codeceptBase);
$writeRun('dropped', ['tests' => $codeceptDropped]);
[$ctDropped, $ctDroppedOut] = run_script('compare-tool-runs.php', ['dropped', 'tests'], $cmp, $cmpState);
check('compare: a test that passed in the baseline and is skipped now -> REGRESSION', $ctDropped === 1 && str_contains($ctDroppedOut, '+ PyzTest\\Zed\\Foo Business: FooFacadeTest: Calculates price: skipped now, passed in the baseline'));
check('compare: a test that passed in the baseline and is not in the run -> listed', str_contains($ctDroppedOut, '+ PyzTest\\Zed\\Bar Business: BarFacadeTest: Reads bar: not in this run, passed in the baseline'));
check('compare: the red test of the baseline stays out of the list', !str_contains($ctDroppedOut, 'Rounds tax'));
[$ctNoRun] = run_script('compare-tool-runs.php', ['nothing'], $cmp, $cmpState);
[$ctMissingLog] = run_script('compare-tool-runs.php', ['detect', 'sniffer'], $cmp, $cmpState);
check('compare: no log of the run, or of a named tool -> exit 2', $ctNoRun === 2 && $ctMissingLog === 2);

// --- tools-report: aborted and incomplete runs, memory limit, actor classes, message groups, no-signal suites ---
$aborted = "Business Tests (2) ----\n✔ FooTest: A (0.01s)\n\nFATAL ERROR. TESTS NOT FINISHED.\nAllowed memory size of 1073741824 bytes exhausted (tried to allocate 294912 bytes)\nin /data/vendor/composer/ClassLoader.php:576\n";
check('tool output: the stop reason of an aborted run names the exhausted memory limit', to_stop_reason($aborted) === 'memory limit of 1024M exhausted' && to_stop_reason("FATAL ERROR. TESTS NOT FINISHED.\n\nCall to undefined method X::y()\n") === 'Call to undefined method X::y()');
$stubOutput('tests', $aborted, 255);
[$rtAbort, $rtAbortOut] = run_script('run-tools.php', ['final', 'tests'], $runner, $runnerState, $stubEnv);
check('run-tools: a test run that stopped at the memory limit -> aborted, with the --memory-limit to use, exit 1', $rtAbort === 1 && str_contains($rtAbortOut, 'aborted: the memory limit of 1024M was exhausted') && str_contains($rtAbortOut, '--memory-limit 2048M') && !is_file($runnerState . '/failing-tests-final.txt'));
$stubOutput('tests', $codeceptBase, 0);
[$rtMem] = run_script('run-tools.php', ['final', 'tests', '--memory-limit', '2048M'], $runner, $runnerState, $stubEnv);
check('run-tools: --memory-limit adds Codeception\'s settings override, quoted for the shell in the container', $rtMem === 0 && str_contains((string)file_get_contents($stub . '/calls.log'), 'codecept run -o "settings: memory_limit: 2048M"'));
[$rtMemBad] = run_script('run-tools.php', ['final', 'tests', '--memory-limit', 'lots'], $runner, $runnerState, $stubEnv);
check('run-tools: a --memory-limit that is not a memory size -> exit 2', $rtMemBad === 2);
$incomplete = " [ERROR] Found 1 error\n\n⚠️  Result is incomplete because of severe errors. ⚠️\n   Fix these errors first and then re-run PHPStan to get all reported errors.\n";
$stubOutput('phpstan', $incomplete, 1);
[$rtInc, $rtIncOut] = run_script('run-tools.php', ['final', 'phpstan'], $runner, $runnerState, $stubEnv);
check('run-tools: a PHPStan run that a severe error stopped -> incomplete, exit 1', $rtInc === 1 && str_contains($rtIncOut, 'incomplete: the PHPStan result is incomplete') && to_phpstan_count($incomplete) === null);
$stubOutput('phpstan', " [OK] No errors\n", 0);
$actors = $tmp . '/actors';
write_file($actors . '/composer.json', "{}\n");
write_file($actors . '/docker/sdk', (string)file_get_contents($runner . '/docker/sdk'));
chmod($actors . '/docker/sdk', 0755);
write_file($actors . '/tests/PyzTest/Zed/Foo/_support/FooBusinessTester.php', "<?php\nnamespace PyzTest\\Zed\\Foo;\nclass FooBusinessTester extends \\Codeception\\Actor\n{\n    use _generated\\FooBusinessTesterActions;\n}\n");
check('run-tools: a tester class without its generated actions trait is found', rt_missing_actor_traits($actors) === ['tests/PyzTest/Zed/Foo/_support/FooBusinessTester.php']);
[$rtActors, $rtActorsOut] = run_script('run-tools.php', ['final', 'sniffer', '--pin-dir', $runnerState], $actors, $actors . '/.state', $stubEnv);
check('run-tools: the sniffer without codecept-build while actor classes are missing -> exit 2, names the command', $rtActors === 2 && str_contains($rtActorsOut, 'run-tools.php final codecept-build sniffer'));
[$rtActorsBuilt] = run_script('run-tools.php', ['final', 'sniffer', 'codecept-build', '--pin-dir', $runnerState], $actors, $actors . '/.state', $stubEnv);
check('run-tools: with codecept-build in the call the sniffer runs', $rtActorsBuilt !== 2 && is_file($actors . '/.state/sniff-final.txt'));
write_file($actors . '/tests/PyzTest/Zed/Foo/_support/_generated/FooBusinessTesterActions.php', "<?php\n");
check('run-tools: a generated actions trait on disk -> nothing missing', rt_missing_actor_traits($actors) === []);

$writeRun('incomplete', ['phpstan' => $incomplete]);
[$ctInc, $ctIncOut] = run_script('compare-tool-runs.php', ['incomplete', 'phpstan', '--baseline', 'phase0'], $cmp, $cmpState);
check('compare: an incomplete PHPStan run -> NO RESULT, never ok, exit 1', $ctInc === 1 && preg_match('/^phpstan\s+NO RESULT .*incomplete/m', $ctIncOut) === 1);
write_file($cmpState . '/phpstan-post-tooling.txt', $incomplete . "exit 1\n");
$writeRun('both', ['phpstan' => $incomplete]);
[$ctIncBase, $ctIncBaseOut] = run_script('compare-tool-runs.php', ['both', 'phpstan'], $cmp, $cmpState);
check('compare: an incomplete post-tooling baseline -> exit 2, says to re-take it or use --baseline phase0', $ctIncBase === 2 && str_contains($ctIncBaseOut, 'phpstan-post-tooling.txt holds no result') && str_contains($ctIncBaseOut, '--baseline phase0'));
unlink($cmpState . '/phpstan-post-tooling.txt');
$failureList = "There were 3 failures:\n1) FooFacadeTest: Rounds tax\n Test  tests/Foo.php:testRoundsTax\n Step  See response code is 201\n Fail  Expected HTTP Status Code: 201 (Created). Actual Status Code: 404 (Not Found)\n\nScenario Steps:\n 1. \$I->sendPost()\n"
    . "2) BarFacadeTest: Reads bar\n Test  tests/Bar.php:testReadsBar\n\n  [TypeError] Return value must be of type QuoteTransfer, null returned for customer a.b@example.com id 123456  \n\n"
    . "3) BazFacadeTest: Reads baz\n Test  tests/Baz.php:testReadsBaz\n\n  [TypeError] Return value must be of type QuoteTransfer, null returned for customer c.d@example.com id 654321  \n\nFAILURES!\n";
check('tool output: the failure message per test, first line, generated values replaced', to_codecept_failure_messages($failureList) === [
    'FooFacadeTest: Rounds tax' => 'Expected HTTP Status Code: 201 (Created). Actual Status Code: 404 (Not Found)',
    'BarFacadeTest: Reads bar' => '[TypeError] Return value must be of type QuoteTransfer, null returned for customer <email> id <n>',
    'BazFacadeTest: Reads baz' => '[TypeError] Return value must be of type QuoteTransfer, null returned for customer <email> id <n>',
]);
$groupsAfter = "Codeception PHP Testing Framework v5.1.2\nBusiness Tests (4) ----\n✖ FooFacadeTest: Rounds tax (0.01s)\n✖ BarFacadeTest: Reads bar (0.01s)\n✖ BazFacadeTest: Reads baz (0.01s)\n✔ QuxFacadeTest: Reads qux (0.01s)\n----\nTime: 00:01.000, Memory: 40.00 MB\n\n" . $failureList . "Tests: 4, Assertions: 4, Failures: 3.\n";
$groupsBase = "Codeception PHP Testing Framework v5.1.2\nBusiness Tests (4) ----\n✔ FooFacadeTest: Rounds tax (0.01s)\n✔ BarFacadeTest: Reads bar (0.01s)\n✔ BazFacadeTest: Reads baz (0.01s)\n✔ QuxFacadeTest: Reads qux (0.01s)\n----\nTime: 00:01.000, Memory: 40.00 MB\n\nOK (4 tests, 4 assertions)\n";
$grp = $tmp . '/groups';
write_file($grp . '/composer.json', "{}\n");
write_file($grp . '/.state/codecept-baseline.txt', $groupsBase . "exit 0\n");
write_file($grp . '/.state/codecept-final.txt', $groupsAfter . "exit 1\n");
[$ctGrp, $ctGrpOut] = run_script('compare-tool-runs.php', ['final', 'tests'], $grp, $grp . '/.state');
check('compare: new failures grouped by message, the largest group first, each test under its group', $ctGrp === 1 && str_contains($ctGrpOut, '3 new in 2 message group(s)')
    && preg_match('/\n  2x \[TypeError\] Return value must be of type QuoteTransfer[^\n]*\n    \+ Business: BarFacadeTest: Reads bar\n    \+ Business: BazFacadeTest: Reads baz\n  1x Expected HTTP Status Code: 201[^\n]*\n    \+ Business: FooFacadeTest: Rounds tax\n/', $ctGrpOut) === 1);
check('compare: the report holds the message groups', count(read_json($grp . '/.state/tool-comparison-final.json')['tools']['tests']['groups'] ?? []) === 2);
[$ctGrpLimit, $ctGrpLimitOut] = run_script('compare-tool-runs.php', ['final', 'tests', '--limit', '0'], $grp, $grp . '/.state');
check('compare: --limit 0 still prints every message group, no test', str_contains($ctGrpLimitOut, '  2x [TypeError]') && str_contains($ctGrpLimitOut, '  1x Expected') && !str_contains($ctGrpLimitOut, '    + '));

$sig = $tmp . '/signal';
write_file($sig . '/composer.json', "{}\n");
write_file($sig . '/.state/codecept-baseline.txt', $codeceptBase . "exit 0\n");
[, $sigOut] = run_script('check-baselines.php', [], $sig, $sig . '/.state');
check('baselines: a NOTE names each suite with more than 10 % red tests', str_contains($sigOut, 'NOTE: 1 test suite(s) with more than 10 % red tests') && str_contains($sigOut, 'PyzTest\\Zed\\Foo Business: 1 of 2 red (codecept-baseline.txt)') && !str_contains($sigOut, 'Bar Business:'));
write_file($sig . '/.state/phpstan-post-tooling.txt', $incomplete . "exit 1\n");
write_file($sig . '/.state/codecept-post-tooling.txt', "PHP Fatal error:  Type of Pyz\\Zed\\Foo\\FooConfig::NAME must be string\nexit 255\n");
[, $sigPostOut] = run_script('check-baselines.php', [], $sig, $sig . '/.state');
check('baselines: a post-tooling re-take that the upgraded code stopped -> fix that error first, then re-take', preg_match('/NO RESULT\s+phpstan-post-tooling\.txt .*fix that error first/', $sigPostOut) === 1 && preg_match('/NO RESULT\s+codecept-post-tooling\.txt .*check-typed-members\.php/', $sigPostOut) === 1);

// --- detector summaries, Phase 0 results and run-detectors ---
$det = $tmp . '/detectors';
$detState = $det . '/.state';
write_file($det . '/composer.json', "{}\n");
write_file($det . '/vendor/autoload.php', <<<'PHP'
<?php
namespace Spryker\Zed\Old\Communication\Plugin { /** @deprecated Use NewPlugin. */ class OldPlugin {} }
namespace Spryker\Shared\Kept { interface KeptConstants { public const A = 'a'; } }
namespace Spryker\Zed\Base { class BaseConfig { protected const string NAME = 'x'; protected const int SIZE = 1; } }
PHP);
$providerUses = static fn (array $plugins): string => "<?php\nnamespace Pyz\\Zed\\Foo;\n" . implode('', array_map(static fn (string $p): string => "use $p;\n", $plugins)) . "class FooDependencyProvider {}\n";
write_file($det . '/src/Pyz/Zed/Foo/FooDependencyProvider.php', $providerUses(['Spryker\\Zed\\Gone\\Communication\\Plugin\\GonePlugin', 'Spryker\\Zed\\Old\\Communication\\Plugin\\OldPlugin']));
write_file($det . '/src/Pyz/Zed/Foo/FooConfig.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nuse Spryker\\Zed\\Base\\BaseConfig;\nclass FooConfig extends BaseConfig { protected const NAME = 'y'; }\n");
write_file($det . '/config/Shared/config_default.php', "<?php\nuse Spryker\\Shared\\Kept\\KeptConstants;\nuse Spryker\\Shared\\Gone\\GoneConstants;\n\$config[GoneConstants::B] = 2;\n");

[$puBase, $puBaseOut] = run_script('check-plugin-usage.php', ['--baseline'], $det, $detState);
[$ccBase] = run_script('check-config-constants.php', ['--baseline'], $det, $detState);
[$tmBase] = run_script('check-typed-members.php', ['--baseline'], $det, $detState);
check('detectors: --baseline keeps the Phase 0 result in its own file, exit codes unchanged', $puBase === 1 && $ccBase === 1 && $tmBase === 1 && is_file($detState . '/plugin-usage-baseline.json') && is_file($detState . '/config-constants-baseline.json') && is_file($detState . '/typed-members-baseline.json'));
check('detectors: verdict line with the detector, FOUND and a count per category', str_starts_with($puBaseOut, 'check-plugin-usage: FOUND missing 1, deprecated 1, porting 0') && !str_contains($puBaseOut, 'Full report') && !str_contains($puBaseOut, 'plugin-usage-report.json'));
check('detectors: one line per finding, no Phase 0 marks in the baseline run', str_contains($puBaseOut, "\n  MISSING Spryker\\Zed\\Gone\\Communication\\Plugin\\GonePlugin used in src/Pyz/Zed/Foo/FooDependencyProvider.php\n") && !str_contains($puBaseOut, '[new]'));
$puBaselineCopy = (string)file_get_contents($detState . '/plugin-usage-baseline.json');
[$puAgain, $puAgainOut] = run_script('check-plugin-usage.php', ['--baseline'], $det, $detState);
check('baseline: without composer.lock.before, --baseline over an existing Phase 0 result -> exit 2, the result stays', !is_file($detState . '/composer.lock.before') && $puAgain === 2 && str_contains($puAgainOut, 'plugin-usage-baseline.json exists') && file_get_contents($detState . '/plugin-usage-baseline.json') === $puBaselineCopy);
[$ccAgain] = run_script('check-config-constants.php', ['--baseline'], $det, $detState);
[$tmAgain] = run_script('check-typed-members.php', ['--baseline'], $det, $detState);
check('baseline: config-constants and typed-members refuse the same way', $ccAgain === 2 && $tmAgain === 2);
[$puForceAgain] = run_script('check-plugin-usage.php', ['--baseline', '--force'], $det, $detState);
check('baseline: --force replaces it, exit code of a normal run', $puForceAgain === 1);

write_file($det . '/src/Pyz/Zed/Foo/FooDependencyProvider.php', $providerUses(['Spryker\\Zed\\Gone\\Communication\\Plugin\\GonePlugin', 'Spryker\\Zed\\Gone2\\Communication\\Plugin\\Gone2Plugin', 'Spryker\\Zed\\Old\\Communication\\Plugin\\OldPlugin']));
write_file($det . '/config/Shared/config_default.php', "<?php\nuse Spryker\\Shared\\Kept\\KeptConstants;\nuse Spryker\\Shared\\Gone\\GoneConstants;\n\$config[GoneConstants::B] = 2;\n\$config[KeptConstants::MISSING] = 3;\n");
write_file($det . '/src/Pyz/Zed/Foo/FooConfig.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nuse Spryker\\Zed\\Base\\BaseConfig;\nclass FooConfig extends BaseConfig { protected const NAME = 'y'; protected const SIZE = 2; }\n");
[$pu, $puOut] = run_script('check-plugin-usage.php', [], $det, $detState);
$puLines = explode("\n", trim($puOut));
check('plugin-usage: only the new finding is listed, with the count Phase 0 already had', str_contains($puLines[0], '(1 new, 2 in Phase 0)') && str_starts_with($puLines[1] ?? '', '  [new] MISSING Spryker\\Zed\\Gone2') && count($puLines) === 2);
$puReport = read_json($detState . '/plugin-usage-report.json');
check('plugin-usage: the report keeps every finding, marked inBaseline', count($puReport['missing'] ?? []) === 2 && ($puReport['missing'][0]['inBaseline'] ?? null) === true && ($puReport['missing'][1]['inBaseline'] ?? null) === false && ($puReport['deprecated'][0]['inBaseline'] ?? null) === true);
[$cc, $ccOut] = run_script('check-config-constants.php', [], $det, $detState);
check('config-constants: the new problem listed, the Phase 0 one counted only', $cc === 1 && str_contains($ccOut, '(1 new, 1 in Phase 0)') && str_contains($ccOut, '[new] CONSTANT_MISSING') && !str_contains($ccOut, 'TYPE_MISSING Spryker'));
[$tm, $tmOut] = run_script('check-typed-members.php', [], $det, $detState);
check('typed-members: the new fatal listed, the Phase 0 one counted only', $tm === 1 && str_contains($tmOut, '(1 new, 1 in Phase 0)') && str_contains($tmOut, '[new] CONSTANT Pyz\\Zed\\Foo\\FooConfig::SIZE') && !str_contains($tmOut, 'FooConfig::NAME'));
write_file($det . '/src/Pyz/Zed/Foo/FooConfig.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nuse Spryker\\Zed\\Base\\BaseConfig;\nclass FooConfig extends BaseConfig { protected const NAME = 'y'; }\n");
[$tmOld, $tmOldOut] = run_script('check-typed-members.php', [], $det, $detState);
check('typed-members: exit 1 also when every finding is from Phase 0', $tmOld === 1 && str_contains($tmOldOut, '(0 new, 1 in Phase 0)'));

[, $puLimitOut] = run_script('check-plugin-usage.php', ['--limit', '1'], $det, $tmp . '/detectors-no-baseline');
check('summary: --limit caps the findings and prints the complete command for the rest, with the categories that have more', substr_count($puLimitOut, "\n  MISSING") + substr_count($puLimitOut, "\n  DEPRECATED") === 1 && preg_match('#\n  \(2 more: SPRYKER_UPGRADE_STATE_DIR=\S+ php \$UP/check-plugin-usage\.php --category MISSING,DEPRECATED --limit 3\)\n#', $puLimitOut) === 1);
preg_match('#\(2 more: (.+)\)\n#', $puLimitOut, $puRerun);
$puRerunArgs = array_slice(explode(' ', str_replace('php $UP/', '', preg_replace('/^SPRYKER_UPGRADE_STATE_DIR=\S+ /', '', $puRerun[1] ?? ''))), 1);
[$puRerunCode, $puRerunOut] = run_script('check-plugin-usage.php', $puRerunArgs, $det, $tmp . '/detectors-no-baseline');
check('summary: the printed command lists the rest, with no "more" line', $puRerunCode === 1 && substr_count($puRerunOut, "\n  MISSING") === 2 && substr_count($puRerunOut, "\n  DEPRECATED") === 1 && !str_contains($puRerunOut, ' more: '));
[$puZero, $puZeroOut] = run_script('check-plugin-usage.php', ['--limit=0'], $det, $tmp . '/detectors-no-baseline');
check('summary: --limit 0 prints the counts only', $puZero === 1 && !str_contains($puZeroOut, "\n  MISSING") && !str_contains($puZeroOut, "\n  DEPRECATED") && !str_contains($puZeroOut, ' more: '));
check('summary: findings without a Phase 0 result -> the verdict and one note that names the missing file', count(explode("\n", trim($puZeroOut))) === 2 && str_contains($puZeroOut, 'NOTE: no Phase 0 result (plugin-usage-baseline.json)'));
[$puBadLimit] = run_script('check-plugin-usage.php', ['--limit', 'all'], $det, $detState);
check('summary: a --limit that is not a number -> exit 2', $puBadLimit === 2);
ob_start();
spryker_upgrade_print_summary('x', false, ['a' => 0], [], null, $det, 10);
check('summary: no finding -> OK', trim((string)ob_get_clean()) === 'x: OK a 0');
ob_start();
spryker_upgrade_print_summary('x', false, ['informational' => 2], [spryker_upgrade_finding('INFO', 'a')], null, $det, 10);
check('summary: counts without the exit-1 condition -> OK, the findings still listed', str_starts_with((string)ob_get_clean(), "x: OK informational 2\n  INFO a\n"));
check('summary: a long field is cut to about 120 characters', strlen(spryker_upgrade_short(str_repeat('word ', 60))) === 120 && str_ends_with(spryker_upgrade_short(str_repeat('word ', 60)), '...'));

[$puCat, $puCatOut] = run_script('check-plugin-usage.php', ['--category', 'deprecated'], $det, $detState);
check('plugin-usage: a one-line docblock note has no trailing */', str_contains($puCatOut, '(note: Use NewPlugin.)') || (str_contains($puCatOut, 'Use NewPlugin.') && !str_contains($puCatOut, 'NewPlugin. */')));
check('summary: --category prints only that category, the Phase 0 entries marked, the exit code unchanged', $puCat === 1 && str_contains($puCatOut, "\n  [Phase 0] DEPRECATED Spryker\\Zed\\Old\\Communication\\Plugin\\OldPlugin used in src/Pyz/Zed/Foo/FooDependencyProvider.php note: Use NewPlugin.") && !str_contains($puCatOut, 'MISSING Spryker'));
[, $puCatMissingOut] = run_script('check-plugin-usage.php', ['--category=missing,porting', '--limit', '1'], $det, $detState);
check('summary: --category takes a comma list; --limit caps it and prints the complete command', substr_count($puCatMissingOut, "\n  [") === 1 && preg_match('#\(1 more: SPRYKER_UPGRADE_STATE_DIR=\S+ php \$UP/check-plugin-usage\.php --category MISSING --limit 2\)#', $puCatMissingOut) === 1);
[$puCatNone, $puCatNoneOut] = run_script('check-plugin-usage.php', ['--category', 'porting'], $det, $detState);
check('summary: a category without a finding says so, exit code unchanged', $puCatNone === 1 && str_contains($puCatNoneOut, '  (no finding in --category porting)'));
[$puCatUnknown, $puCatUnknownErr] = run_script('check-plugin-usage.php', ['--category', 'nope'], $det, $detState);
check('summary: an unknown --category -> exit 2 with the category names', $puCatUnknown === 2 && str_contains($puCatUnknownErr, '--category nope: not a category of check-plugin-usage. Categories: MISSING, DEPRECATED, PORTING'));
[$puCatBad] = run_script('check-plugin-usage.php', ['--category'], $det, $detState);
check('summary: --category without a name -> exit 2', $puCatBad === 2);

// --- Phase 0 result: a finding that changes after the update is new; the result is kept ---
$keyDir = $tmp . '/detectors-key';
$keyState = $keyDir . '/.state';
$keyAutoload = static fn (string $vendor): string => "<?php\n" . $vendor . "\nnamespace { spl_autoload_register(static function (string \$c): void { \$f = __DIR__ . '/../src/' . str_replace('\\\\', '/', \$c) . '.php'; if (is_file(\$f)) { require \$f; } }); }\n";
write_file($keyDir . '/composer.json', "{}\n");
write_file($keyDir . '/vendor/autoload.php', $keyAutoload(
    "namespace Spryker\\Zed\\Old\\Communication\\Plugin { /** @deprecated Use NewPlugin. */ class OldPlugin {} }\n"
    . "namespace Spryker\\Zed\\Api\\Dependency\\Plugin { /** @deprecated Use NewPluginInterface. */ interface OldPluginInterface {} }"
));
write_file($keyDir . '/src/Pyz/Zed/Foo/FooDependencyProvider.php', $providerUses(['Spryker\\Zed\\Old\\Communication\\Plugin\\OldPlugin']));
write_file($keyDir . '/src/Pyz/Zed/Foo/Communication/Plugin/FooPlugin.php', "<?php\nnamespace Pyz\\Zed\\Foo\\Communication\\Plugin;\nclass FooPlugin implements \\Spryker\\Zed\\Api\\Dependency\\Plugin\\OldPluginInterface {}\n");
write_file($keyDir . '/composer.lock', "{\"packages\": []}\n");
write_file($keyState . '/composer.lock.before', "{\"packages\": []}\n");
[$keyBase, $keyBaseOut] = run_script('check-plugin-usage.php', ['--baseline'], $keyDir, $keyState);
check('plugin-usage: Phase 0 with a deprecated plugin and a project plugin on a deprecated interface', $keyBase === 0 && str_starts_with($keyBaseOut, 'check-plugin-usage: OK missing 0, deprecated 1, porting 1'));
write_file($keyDir . '/vendor/autoload.php', $keyAutoload("namespace Spryker\\Zed\\Old\\Communication\\Plugin { /** @deprecated Use OtherPlugin. */ class OldPlugin {} }"));
write_file($keyDir . '/composer.lock', "{\"packages\": [{\"name\": \"spryker/api\", \"version\": \"2.0.0\"}]}\n");
[, $keyOut] = run_script('check-plugin-usage.php', [], $keyDir, $keyState);
check('plugin-usage: a changed deprecation note and a plugin that no longer loads are new findings', str_contains($keyOut, '(2 new, 0 in Phase 0)') && str_contains($keyOut, '[new] DEPRECATED Spryker\\Zed\\Old\\Communication\\Plugin\\OldPlugin used in src/Pyz/Zed/Foo/FooDependencyProvider.php note: Use OtherPlugin.') && str_contains($keyOut, '[new] PORTING Pyz\\Zed\\Foo\\Communication\\Plugin\\FooPlugin: Class no longer loads'));
[$keyAgain, $keyAgainOut] = run_script('check-plugin-usage.php', ['--baseline'], $keyDir, $keyState);
check('baseline: --baseline over an existing Phase 0 result -> exit 2, the result stays', $keyAgain === 2 && str_contains($keyAgainOut, 'plugin-usage-baseline.json exists') && str_contains($keyAgainOut, '--force') && str_contains((string)file_get_contents($keyState . '/plugin-usage-baseline.json'), 'Use NewPlugin.'));
[$keyRd, $keyRdOut] = run_script('run-detectors.php', ['phase0'], $keyDir, $keyState);
check('run-detectors: phase0 after the update names the refused detector', $keyRd === 2 && str_contains($keyRdOut, 'check-plugin-usage: DID NOT RUN (exit 2): plugin-usage-baseline.json exists'));
[$keyForce] = run_script('check-plugin-usage.php', ['--baseline', '--force'], $keyDir, $keyState);
check('baseline: --force records the Phase 0 result again', $keyForce === 0 && str_contains((string)file_get_contents($keyState . '/plugin-usage-baseline.json'), 'Use OtherPlugin.'));
write_file($keyState . '/plugin-usage-baseline.json', "{not json\n");
[, $keyBadOut] = run_script('check-plugin-usage.php', [], $keyDir, $keyState);
check('baseline: a Phase 0 result that is not valid JSON -> a note', str_contains($keyBadOut, 'NOTE: plugin-usage-baseline.json is not valid JSON'));
check('run-detectors: --force reaches the --baseline detectors only', rd_plan('phase0', [], true)[3] === ['check-plugin-usage.php', ['--baseline', '--force']] && rd_plan('phase0', [], true)[1] === ['check-dead-overrides.php', ['snapshot']]);

// --- run-detectors phase0 keeps the snapshots of an earlier Phase 0 ---
$snapDir = $tmp . '/detectors-snapshots';
$snapState = $snapDir . '/.state';
write_file($snapDir . '/composer.json', "{}\n");
write_file($snapDir . '/vendor/autoload.php', "<?php\n");
mkdir($snapDir . '/src/Pyz', 0777, true);
$snapFiles = ['override-map.json', 'twig-shadow-map.json', 'vendor-baseline/spryker/foo/src/Spryker/Yves/Foo/Theme/default/foo.twig', 'constant-overrides-baseline.json'];
foreach ($snapFiles as $snapFile) {
    write_file($snapState . '/' . $snapFile, "pre-update\n");
}
$snapKept = static fn (): bool => array_filter($snapFiles, static fn (string $f): bool => @file_get_contents($snapState . '/' . $f) !== "pre-update\n") === [];
[, $snapOut] = run_script('run-detectors.php', ['phase0'], $snapDir, $snapState);
check('run-detectors: phase0 over existing snapshots skips the snapshot detectors and keeps their files', $snapKept()
    && str_contains($snapOut, "check-dead-overrides: SKIPPED: override-map.json exists. The Phase 0 snapshot is kept; add --force to record it again.\n")
    && str_contains($snapOut, 'twig-shadow-map: SKIPPED: twig-shadow-map.json exists')
    && str_contains($snapOut, 'check-constant-overrides: SKIPPED: constant-overrides-baseline.json exists'));
[, $snapForceOut] = run_script('run-detectors.php', ['phase0', '--force'], $snapDir, $snapState);
check('run-detectors: phase0 --force records the snapshots again', !str_contains($snapForceOut, 'SKIPPED')
    && (string)@file_get_contents($snapState . '/override-map.json') !== "pre-update\n"
    && !is_file($snapState . '/' . $snapFiles[2]));

check('run-detectors: Phase 0 order of the skill text, with --baseline on the detectors without a snapshot; coverage-gaps is not in it (Phase 0.5, container)', array_map(static fn (array $c): string => $c[0] . ' ' . implode(' ', $c[1]), rd_plan('phase0', [])) === [
    'check-platform-alignment.php ', 'check-dead-overrides.php snapshot', 'twig-shadow-map.php snapshot', 'check-plugin-usage.php --baseline',
    'check-config-constants.php --baseline', 'check-typed-members.php --baseline', 'check-constraint-style.php ',
    'check-vendor-class-replacement.php ', 'check-constant-overrides.php --snapshot',
]);
check('run-detectors: --typed-members-dir adds to src/Pyz', rd_plan('phase3', ['vendor/x/Bundles'])[0] === ['check-typed-members.php', ['src/Pyz', 'vendor/x/Bundles']]);
check('run-detectors: the verdict line may carry the mode after the name', rd_has_verdict('twig-shadow-map', "twig-shadow-map diff (1 shadowed vendor files): FOUND VENDOR_FILE_CHANGED 1\n") && rd_has_verdict('x', "x: OK\n") && !rd_has_verdict('x', "Fatal error\n") && !rd_has_verdict('x', ''));
[$rd, $rdOut] = run_script('run-detectors.php', ['phase3', '--limit', '1', '--typed-members-dir', 'no/such/dir'], $det, $detState);
preg_match_all('/^([a-z-]+): /m', $rdOut, $rdNames);
check('run-detectors: Phase 3 runs check-typed-members first, then the skill order', $rdNames[1] === ['check-typed-members', 'list-major-bumps', 'check-dead-overrides', 'twig-shadow-map', 'check-plugin-usage', 'check-config-constants', 'check-constant-overrides', 'check-performance']);
check('run-detectors: a detector that fails to run is named with its error, the others still run, exit 2', $rd === 2 && str_contains($rdOut, 'list-major-bumps: DID NOT RUN (exit 2): No baseline at') && str_contains($rdOut, 'check-plugin-usage: FOUND') && str_contains($rdOut, 'Did not run: list-major-bumps'));
check('run-detectors: the first stderr line of a detector is printed under its output', str_contains($rdOut, "  stderr: Skipping missing directory: no/such/dir\n"));
[, $rdZeroOut] = run_script('run-detectors.php', ['phase3', '--limit', '0'], $det, $detState);
check('run-detectors: --limit reaches each detector', !str_contains($rdZeroOut, '[new]') && str_contains($rdOut, '[new]'));
[$rdBad] = run_script('run-detectors.php', ['phase9'], $det, $detState);
check('run-detectors: unknown phase -> exit 2', $rdBad === 2);
$silent = $tmp . '/detectors-silent';
write_file($silent . '/composer.json', "{}\n");
write_file($silent . '/vendor/autoload.php', "<?php\nexit(1);\n");
mkdir($silent . '/src/Pyz', 0777, true);
[$rdSilent, $rdSilentOut] = run_script('run-detectors.php', ['phase3'], $silent, $silent . '/.state');
check('run-detectors: exit 1 without a verdict line -> DID NOT RUN', $rdSilent === 2 && str_contains($rdSilentOut, 'check-typed-members: DID NOT RUN (exit 1): no verdict line'));

// --- detector printers: the field to act on, FOUND only on the exit-1 condition ---
$dead = $tmp . '/dead';
$deadState = $dead . '/.state';
$deadVendor = static fn (string $base): string => "<?php\nnamespace Spryker\\Zed\\Base { class BaseModel { $base } }\nnamespace { spl_autoload_register(static function (string \$c): void { \$f = __DIR__ . '/../src/' . str_replace('\\\\', '/', \$c) . '.php'; if (is_file(\$f)) { require \$f; } }); }\n";
write_file($dead . '/composer.json', "{}\n");
write_file($dead . '/vendor/autoload.php', $deadVendor('public function read() {} public function write() {}'));
write_file($dead . '/src/Pyz/Zed/Foo/Reader.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nclass Reader extends \\Spryker\\Zed\\Base\\BaseModel { public function read() {} }\n");
write_file($dead . '/src/Pyz/Zed/Foo/Writer.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nclass Writer extends \\Spryker\\Zed\\Base\\BaseModel { public function write() {} }\n");
[$deadSnap, $deadSnapOut] = run_script('check-dead-overrides.php', ['snapshot'], $dead, $deadState);
check('dead-overrides: snapshot -> OK, exit 0', $deadSnap === 0 && str_starts_with($deadSnapOut, 'check-dead-overrides snapshot (2 vendor-method overrides recorded): OK'));
write_file($dead . '/vendor/autoload.php', $deadVendor('public function write() {}'));
write_file($dead . '/src/Pyz/Zed/Foo/Writer.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nclass Writer extends \\Spryker\\Zed\\Gone\\GoneModel { public function write() {} }\n");
write_file($dead . '/src/Pyz/Zed/Foo/Broken.php', "<?php\nnamespace Pyz\\Zed\\Foo;\nclass Broken extends \\Spryker\\Zed\\Gone\\GoneModel {}\n");
[$deadVerify, $deadOut] = run_script('check-dead-overrides.php', ['verify'], $dead, $deadState);
check('dead-overrides: an orphaned override names the vendor class that declared the method', $deadVerify === 1 && str_contains($deadOut, "\n  OVERRIDE_ORPHANED Pyz\\Zed\\Foo\\Reader::read declared in Spryker\\Zed\\Base\\BaseModel\n"));
check('dead-overrides: the file that follows from the class name is left out, the legend says so', !str_contains($deadOut, 'src/Pyz/Zed/Foo/Reader.php') && str_contains($deadOut, '(no `in <file>`: the class file is src/<namespace path>.php)'));
check('dead-overrides: a broken class prints its load error, without an empty method or file', str_contains($deadOut, '  CLASS_BROKEN Pyz\\Zed\\Foo\\Writer::write: Class "Spryker\\Zed\\Gone\\GoneModel" not found') && str_contains($deadOut, '  CLASS_BROKEN Pyz\\Zed\\Foo\\Broken: Class') && !str_contains($deadOut, '::-'));
check('dead-overrides: one action line for the broken classes, with the complete command', substr_count($deadOut, 'For each CLASS_BROKEN: ') === 1 && str_contains($deadOut, 'php -r \'require "vendor/autoload.php"; new ReflectionClass("<class>");\''));

$shadow = $tmp . '/shadow';
$shadowState = $shadow . '/.state';
$shadowVendor = $shadow . '/vendor/spryker-shop/foo-widget/src/SprykerShop/Yves/FooWidget/Theme/default';
$shadowProject = $shadow . '/src/Pyz/Yves/FooWidget/Theme/default';
write_file($shadow . '/composer.json', "{}\n");
write_file($shadowVendor . '/views/same.twig', "a\nb\nc\n");
write_file($shadowProject . '/views/same.twig', "a\nb\nc\n");
write_file($shadowVendor . '/views/own.twig', "a\nb\nc\n");
write_file($shadowProject . '/views/own.twig', "a\nproject\nc\n");
[$shadowSnap, $shadowSnapOut] = run_script('twig-shadow-map.php', ['snapshot'], $shadow, $shadowState);
check('twig-shadow-map: snapshot -> OK, exit 0', $shadowSnap === 0 && str_contains($shadowSnapOut, ': OK'));
write_file($shadowVendor . '/views/same.twig', "a\nb\nc\nd\n");
write_file($shadowVendor . '/views/own.twig', "a\nvendor\nc\n");
write_file($shadowVendor . '/views/added.twig', "x\n");
[$shadowDiff, $shadowOut] = run_script('twig-shadow-map.php', ['diff'], $shadow, $shadowState);
check('twig-shadow-map: a changed vendor file prints its merge command', $shadowDiff === 1 && str_contains($shadowOut, '  VENDOR_FILE_CHANGED src/Pyz/Yves/FooWidget/Theme/default/views/own.twig vendor: vendor/spryker-shop/foo-widget/src/SprykerShop/Yves/FooWidget/Theme/default/views/own.twig')
    && substr_count($shadowOut, 'git merge-file') === 1 && str_contains($shadowOut, '  For each VENDOR_FILE_CHANGED: port the vendor change with a three-way merge: git merge-file -p <project file> .state/vendor-baseline/<vendor file> <vendor file>'));
check('twig-shadow-map: a new vendor file is listed as information', str_contains($shadowOut, 'NEW_VENDOR_FILE vendor/spryker-shop/foo-widget/src/SprykerShop/Yves/FooWidget/Theme/default/views/added.twig'));
[$mergeDry, $mergeDryOut] = run_script('merge-shadowed-files.php', ['--dry-run'], $shadow, $shadowState);
check('merge-shadowed-files: a conflicted merge -> FOUND, listed, exit 1; nothing written', $mergeDry === 1 && str_contains($mergeDryOut, ': FOUND CLEAN 0, IDENTICAL') && str_contains($mergeDryOut, '  CONFLICTED src/Pyz/Yves/FooWidget/Theme/default/views/own.twig') && (string)file_get_contents($shadowProject . '/views/same.twig') === "a\nb\nc\n");
unlink($shadowProject . '/views/own.twig');
[$mergeIdentical, $mergeIdenticalOut] = run_script('merge-shadowed-files.php', ['--apply'], $shadow, $shadowState);
check('merge-shadowed-files: IDENTICAL only -> OK, exit 0, the vendor version adopted', $mergeIdentical === 0 && str_contains($mergeIdenticalOut, ': OK CLEAN 0, IDENTICAL (override carried no customisation: candidates for deletion) 1') && (string)file_get_contents($shadowProject . '/views/same.twig') === "a\nb\nc\nd\n");

$style = $tmp . '/style';
write_file($style . '/composer.json', json_encode(['require' => ['spryker/foo' => '~1.2.3', 'spryker/bar' => '^2.0.0', 'twig/twig' => '3.20']]) . "\n");
[$styleCode, $styleOut] = run_script('check-constraint-style.php', [], $style, $style . '/.state');
check('constraint-style: patch-locked and third-party pins -> FOUND, one line each, exit 1', $styleCode === 1 && str_contains($styleOut, ': FOUND patch-locked 1, third-party exact pins 1') && str_contains($styleOut, '  PATCH_LOCKED spryker/foo ~1.2.3') && str_contains($styleOut, '  THIRD_PARTY_PINNED twig/twig 3.20'));
[, $styleCatOut] = run_script('check-constraint-style.php', ['--category', 'third_party_pinned'], $style, $style . '/.state');
check('constraint-style: --category prints one category', str_contains($styleCatOut, 'THIRD_PARTY_PINNED twig/twig') && !str_contains($styleCatOut, '  PATCH_LOCKED'));

$replace = $tmp . '/replace';
write_file($replace . '/composer.json', json_encode(['autoload' => ['psr-4' => ['Pyz\\' => 'src/Pyz/']]]) . "\n");
write_file($replace . '/vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\nreturn ['Spryker\\\\Zed\\\\Gui\\\\' => [\$vendorDir . '/spryker/gui/src/Spryker/Zed/Gui']];\n");
write_file($replace . '/vendor/spryker/gui/src/Spryker/Zed/Gui/Table.php', "<?php\nnamespace Spryker\\Zed\\Gui;\nclass Table {}\n");
write_file($replace . '/src/Spryker/Zed/Gui/Table.php', "<?php\nnamespace Spryker\\Zed\\Gui;\nclass Table { public function old() {} }\n");
[$replaceCode, $replaceOut] = run_script('check-vendor-class-replacement.php', [], $replace, $replace . '/.state');
check('vendor-class-replacement: a replaced class prints its diff command, exit 1', $replaceCode === 1 && str_contains($replaceOut, ': FOUND VENDOR_CLASS_REPLACED 1') && str_contains($replaceOut, '  VENDOR_CLASS_REPLACED Spryker\\Zed\\Gui\\Table (4 lines) vendor: vendor/spryker/gui/src/Spryker/Zed/Gui/Table.php') && str_contains($replaceOut, '  For each VENDOR_CLASS_REPLACED: diff -u <vendor file> <class file>'));

$bumps = $tmp . '/bumps';
$bumpsState = $bumps . '/.state';
$lockOf = static fn (array $versions): string => json_encode(['packages' => array_map(static fn (string $n, string $v): array => ['name' => $n, 'version' => $v], array_keys($versions), array_values($versions))]) . "\n";
write_file($bumps . '/composer.json', "{}\n");
write_file($bumpsState . '/composer.lock.before', $lockOf(['spryker/foo-bar' => '1.4.0', 'spryker/baz' => '2.1.0']));
write_file($bumps . '/composer.lock', $lockOf(['spryker/foo-bar' => '2.0.0', 'spryker/baz' => '2.2.0']));
[$bumpsCode, $bumpsOut] = run_script('list-major-bumps.php', [], $bumps, $bumpsState);
check('list-major-bumps: a major bump prints its guide search URL, exit 1', $bumpsCode === 1 && str_contains($bumpsOut, 'list-major-bumps: FOUND major 1') && str_contains($bumpsOut, '  MAJOR spryker/foo-bar 1.4.0 -> 2.0.0 (module FooBar)') && str_contains($bumpsOut, '  For each MAJOR: find and follow its migration guide: https://docs.spryker.com/search?q=migration%20guide%20<module>;'));
write_file($bumps . '/composer.lock', $lockOf(['spryker/foo-bar' => '1.4.0', 'spryker/baz' => '2.2.0']));
[$minorCode, $minorOut] = run_script('list-major-bumps.php', [], $bumps, $bumpsState);
check('list-major-bumps: minor/patch only -> OK, exit 0', $minorCode === 0 && str_starts_with($minorOut, 'list-major-bumps: OK major 0, new 0, removed 0, minor/patch 1'));

// --- check-platform-alignment ---
$platform = $tmp . '/platform';
write_file($platform . '/composer.json', json_encode(['require' => ['php' => '>=8.1'], 'config' => ['platform' => ['php' => '8.4.0']]]) . "\n");
write_file($platform . '/deploy.yml', "image:\n  tag: spryker/php:8.3\n");
[$platformCode, $platformOut] = run_script('check-platform-alignment.php', [], $platform, $platform . '/.state');
check('platform-alignment: a config.platform.php newer than the deployment PHP -> FOUND, one problem with one fix, exit 1', $platformCode === 1 && str_contains($platformOut, 'target 8.3.0): FOUND problems 1') && str_contains($platformOut, '  PROBLEM composer.json sets config.platform.php to 8.4.0, newer than the deployment PHP') && str_contains($platformOut, 'not newer than the deployment PHP 8.3') && !str_contains($platformOut, 'Remove'));
foreach (['8.3.0', '8.3.13', '8.1.0'] as $platformPhp) {
    write_file($platform . '/composer.json', json_encode(['require' => ['php' => '>=8.1'], 'config' => ['platform' => ['php' => $platformPhp]]]) . "\n");
    [$setPlatform, $setPlatformOut] = run_script('check-platform-alignment.php', [], $platform, $platform . '/.state');
    check("platform-alignment: config.platform.php {$platformPhp} on image 8.3 (the deployed minor or lower) -> OK, exit 0", $setPlatform === 0 && str_contains($setPlatformOut, '): OK problems 0'));
}
write_file($platform . '/composer.json', json_encode(['require' => ['php' => '>=8.1']]) . "\n");
[$alignedPlatform, $alignedPlatformOut] = run_script('check-platform-alignment.php', [], $platform, $platform . '/.state');
check('platform-alignment: aligned -> OK, exit 0', $alignedPlatform === 0 && str_contains($alignedPlatformOut, '): OK problems 0'));

git($platform, 'init', '-q');
write_file($platform . '/.gitignore', "/deploy.local.yml\n");
write_file($platform . '/deploy.local.yml', "image:\n  tag: spryker/php:8.5\n");
[$ignoredPlatform, $ignoredPlatformOut] = run_script('check-platform-alignment.php', [], $platform, $platform . '/.state');
check('platform-alignment: a gitignored deploy file is not a deployment -> OK, named in a note', $ignoredPlatform === 0 && str_contains($ignoredPlatformOut, 'target 8.3.0): OK') && str_contains($ignoredPlatformOut, 'ignored by git: deploy.local.yml'));
write_file($platform . '/deploy.ci.yml', "image:\n  tag: spryker/php:8.5\n");
[$disagreePlatform, $disagreePlatformOut] = run_script('check-platform-alignment.php', [], $platform, $platform . '/.state');
check('platform-alignment: tracked deploy files that disagree -> FOUND', $disagreePlatform === 1 && str_contains($disagreePlatformOut, 'deploy files disagree on the PHP image tag'));
unlink($platform . '/deploy.ci.yml');

$lockPackage = static fn(string $name, string $version, string $reference): array => ['name' => $name, 'version' => $version, 'dist' => ['type' => 'zip', 'reference' => $reference]];
write_file($platform . '/composer.lock', json_encode(['packages' => [$lockPackage('spryker/kernel', '3.80.0', 'aaa'), $lockPackage('spryker/log', '3.1.0', 'bbb')], 'packages-dev' => [$lockPackage('phpunit/phpunit', '12.5.0', 'ccc')]]));
[$noVendorCode, $noVendorOut] = run_script('check-platform-alignment.php', ['--vendor'], $platform, $platform . '/.state');
check('platform-alignment --vendor: no vendor/ -> FOUND, exit 1', $noVendorCode === 1 && str_contains($noVendorOut, 'check-platform-alignment --vendor: FOUND vendor packages not matching composer.lock 1'));
write_file($platform . '/vendor/composer/installed.json', json_encode(['packages' => [$lockPackage('spryker/kernel', '3.79.0', 'zzz'), $lockPackage('phpunit/phpunit', '12.5.0', 'ccc'), $lockPackage('spryker/old', '1.0.0', 'ddd')], 'dev' => true]));
[$staleCode, $staleOut] = run_script('check-platform-alignment.php', ['--vendor'], $platform, $platform . '/.state');
check('platform-alignment --vendor: a stale, a missing and an extra package -> 3 VENDOR findings and the fix, exit 1', $staleCode === 1 && str_contains($staleOut, 'not matching composer.lock 3') && str_contains($staleOut, 'VENDOR spryker/kernel lock 3.80.0#aaa vendor 3.79.0#zzz') && str_contains($staleOut, 'VENDOR spryker/log lock 3.1.0#bbb vendor missing') && str_contains($staleOut, 'VENDOR spryker/old lock missing vendor 1.0.0#ddd') && str_contains($staleOut, 'composer install'));
[$staleFullCode, $staleFullOut] = run_script('check-platform-alignment.php', [], $platform, $platform . '/.state');
check('platform-alignment: the full run reports the stale vendor/ too, exit 1', $staleFullCode === 1 && str_contains($staleFullOut, 'vendor packages not matching composer.lock 3'));
write_file($platform . '/vendor/composer/installed.json', json_encode(['packages' => [$lockPackage('spryker/kernel', '3.80.0', 'aaa'), $lockPackage('spryker/log', '3.1.0', 'bbb')], 'dev' => false]));
[$freshCode, $freshOut] = run_script('check-platform-alignment.php', ['--vendor'], $platform, $platform . '/.state');
check('platform-alignment --vendor: vendor/ installed without dev from the lock -> OK, exit 0', $freshCode === 0 && str_contains($freshOut, 'check-platform-alignment --vendor: OK'));

$resolve = $tmp . '/resolve';
$resolveBin = $resolve . '/bin';
write_file($resolve . '/composer.json', "{\n    \"require\": {\n        \"spryker/foo\": \"^1.0.0\"\n    }\n}\n");
write_file($resolveBin . '/composer', "#!/bin/sh\nif [ -f \"\$STUB_DIR/round\" ]; then exit 0; fi\ntouch \"\$STUB_DIR/round\"\necho '  - spryker/feature 2.0.0 requires spryker/foo ^2.0.0 -> found spryker/foo[2.0.0] but it conflicts with your root composer.json require (^1.0.0).'\necho 'Your requirements could not be resolved to an installable set of packages.'\nexit 2\n");
chmod($resolveBin . '/composer', 0755);
[$resolveCode, $resolveOut] = run_script('resolve-constraints.php', [], $resolve, $resolve . '/.state', ['PATH' => $resolveBin . ':' . getenv('PATH'), 'STUB_DIR' => $resolveBin]);
check('resolve-constraints: resolved after a major bump -> OK, the bump listed, exit 0 (composer stubbed, fixture only)', $resolveCode === 0 && str_contains($resolveOut, 'resolve-constraints (resolved): OK major bumps applied 1, unresolved 0') && str_contains($resolveOut, '  MAJOR spryker/foo ^1.0.0 -> ^2.0.0') && str_contains((string)file_get_contents($resolve . '/composer.json'), '"spryker/foo": "^2.0.0"'));

// --- resolve-constraints, unpin-feature-driven-modules, list-major-bumps: problem shapes (agent "resolve") ---
// A PHP composer stub: `show` prints show/<vendor__name>[@<version>].json; `update` prints update-<round>.txt
// and exits with update-<round>.exit (default 2), or exits 0 when no file is left.
$stubComposer = static function (string $bin, array $updates, array $shows): void {
    write_file($bin . '/composer', '#!' . PHP_BINARY . "\n<?php\n"
        . '$a = array_slice($argv, 1); $d = getenv("STUB_DIR"); file_put_contents("$d/calls.log", implode(" ", $a) . "\n", FILE_APPEND);' . "\n"
        . 'if ($a[0] === "show") { $f = "$d/show/" . str_replace("/", "__", $a[1]) . (isset($a[2]) && $a[2][0] !== "-" ? "@" . $a[2] : "") . ".json"; if (!is_file($f)) { exit(1); } echo file_get_contents($f); exit(0); }' . "\n"
        . '$r = (int)@file_get_contents("$d/round") + 1; file_put_contents("$d/round", (string)$r); if (!is_file("$d/update-$r.txt")) { exit(0); }' . "\n"
        . 'echo file_get_contents("$d/update-$r.txt"); exit(is_file("$d/update-$r.exit") ? (int)file_get_contents("$d/update-$r.exit") : 2);' . "\n");
    chmod($bin . '/composer', 0755);
    foreach ($updates as $round => [$text, $exit]) {
        write_file($bin . '/update-' . $round . '.txt', $text);
        write_file($bin . '/update-' . $round . '.exit', (string)$exit);
    }
    foreach ($shows as $name => $data) {
        write_file($bin . '/show/' . str_replace('/', '__', $name) . '.json', json_encode($data));
    }
};
$shapes = $tmp . '/resolve-shapes';
$shapesBin = $shapes . '/bin';
write_file($shapes . '/composer.json', json_encode(['require' => [
    'spryker-feature/example' => '202610.0',
    'spryker/api-example' => '^0.1.0',
    'spryker/example-gui' => '^1.3.0',
    'example/lib' => '^4.2.0',
    'example/pinned' => '4.12.0',
    'example/framework' => '^6.4.0',
    'example/major' => '^2.0.0',
]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$shapesProblems = "Loading composer repositories with package information\nUpdating dependencies\nYour requirements could not be resolved to an installable set of packages.\n\n"
    . "  Problem 1\n    - spryker-feature/example 202610.0 conflicts with spryker/api-example 0.1.0.\n    - Root composer.json requires spryker/api-example ^0.1.0 -> satisfiable by spryker/api-example[0.1.0].\n"
    . "  Problem 2\n    - Root composer.json requires spryker/example-gui ^1.3.0 -> satisfiable by spryker/example-gui[1.3.0, 1.4.0].\n"
    . "    - spryker/example-gui[1.3.0, 1.4.0] require spryker/zed-ui ^3.0.0 -> satisfiable by spryker/zed-ui[3.0.0, 3.5.0].\n"
    . "    - spryker-feature/example 202610.0 requires spryker/zed-ui ^4.0.0 -> satisfiable by spryker/zed-ui[4.0.0].\n"
    . "    - You can only install one version of a package, so only one of these can be installed: spryker/zed-ui[3.0.0, 3.5.0, 4.0.0].\n"
    . "  Problem 3\n    - spryker/zed-ui 4.0.0 requires example/lib ^4.4.6 -> found example/lib[4.4.6] but it conflicts with your root composer.json require (^4.2.0).\n"
    . "  Problem 4\n    - spryker/zed-ui 4.0.0 requires example/pinned ^4.13.0 -> found example/pinned[4.13.0] but it conflicts with your root composer.json require (4.12.0).\n"
    . "  Problem 5\n    - spryker/zed-ui 4.0.0 requires example/framework ^6.4.44 || ^7.4.21 -> found example/framework[v6.4.44, v7.4.21] but these conflict with your root composer.json require (^6.4.0).\n"
    . "  Problem 6\n    - spryker/zed-ui 4.0.0 requires example/major ^3.0.0 -> found example/major[3.0.0] but it conflicts with your root composer.json require (^2.0.0).\n\n"
    . str_repeat("Hint: a long tail of composer output that is no problem line.\n", 300);
$stubComposer($shapesBin, [
    1 => [$shapesProblems, 2],
    2 => ["Lock file operations: 0 installs, 6 updates, 0 removals\nIn GitDownloader.php line 155:\n  The .git directory is missing from vendor/example/suite\n", 1],
], [
    'spryker-feature/example@202610.0' => ['conflicts' => ['spryker/api-example' => '<1.23.0']],
    'spryker/example-gui' => ['versions' => ['2.1.0', '2.0.0', '1.4.0', '1.3.0']],
    'spryker/example-gui@2.0.0' => ['requires' => ['spryker/zed-ui' => '^4.0.0']],
    'spryker/example-gui@2.1.0' => ['requires' => ['spryker/zed-ui' => '^4.0.0']],
]);
[$shapesCode, $shapesOut] = run_script('resolve-constraints.php', [], $shapes, $shapes . '/.state', ['PATH' => $shapesBin . ':' . getenv('PATH'), 'STUB_DIR' => $shapesBin]);
$shapesJson = json_decode((string)file_get_contents($shapes . '/composer.json'), true)['require'] ?? [];
$shapesLog = json_decode((string)file_get_contents($shapes . '/.state/constraint-resolution-log.json'), true);
$shapesNotes = implode("\n", array_column($shapesLog['rounds'][0]['bumps'] ?? [], 'note'));
check('resolve-constraints: "X conflicts with Y" raises Y past the range X declares (composer show), flagged MAJOR', ($shapesJson['spryker/api-example'] ?? '') === '^1.23.0' && isset($shapesLog['majorBumps']['spryker/api-example']));
check('resolve-constraints: a cohort raises the root-pinned holder of the old major to its first release that accepts the new major', ($shapesJson['spryker/example-gui'] ?? '') === '^2.0.0' && isset($shapesLog['majorBumps']['spryker/example-gui']));
check('resolve-constraints: a third-party root pin is raised within its major; a disjunction keeps the current major', ($shapesJson['example/lib'] ?? '') === '^4.4.6' && ($shapesJson['example/framework'] ?? '') === '^6.4.44');
check('resolve-constraints: an exact third-party pin and a third-party major stay for the developer', ($shapesJson['example/pinned'] ?? '') === '4.12.0' && ($shapesJson['example/major'] ?? '') === '^2.0.0' && str_contains($shapesNotes, 'exact third-party pin') && str_contains($shapesNotes, 'third-party major'));
check('resolve-constraints: every problem line is kept in the log, the full output in a state file', count($shapesLog['rounds'][0]['problems'] ?? []) === 16 && str_contains((string)@file_get_contents($shapes . '/.state/resolve-constraints-composer.txt'), 'GitDownloader'));
check('resolve-constraints: composer runs with --dry-run (composer.lock and vendor/ unchanged)', substr_count((string)file_get_contents($shapesBin . '/calls.log'), 'update --dry-run ') === 2);
check('resolve-constraints: a failure after the lock operations is a resolution, with a note, exit 0', $shapesCode === 0 && str_contains($shapesOut, 'resolve-constraints (resolved): OK') && str_contains($shapesOut, 'composer exited 1 after the resolution'));

$unparsed = $tmp . '/resolve-unparsed';
$unparsedBin = $unparsed . '/bin';
write_file($unparsed . '/composer.json', json_encode(['require' => ['example/missing' => '^9.0']]) . "\n");
$stubComposer($unparsedBin, [1 => ["Your requirements could not be resolved to an installable set of packages.\n\n  Problem 1\n    - Root composer.json requires example/missing ^9.0, found example/missing[9.0.0] but these were not loaded, likely because it conflicts with another require.\n\n" . str_repeat("noise\n", 400), 2]], []);
[$unparsedCode, $unparsedOut] = run_script('resolve-constraints.php', [], $unparsed, $unparsed . '/.state', ['PATH' => $unparsedBin . ':' . getenv('PATH'), 'STUB_DIR' => $unparsedBin]);
check('resolve-constraints: an unparsed problem prints its composer line in full, exit 1', $unparsedCode === 1 && str_contains($unparsedOut, '  PROBLEM Root composer.json requires example/missing ^9.0, found example/missing[9.0.0] but these were not loaded'));

$unpin = $tmp . '/unpin';
write_file($unpin . '/composer.lock', json_encode(['packages' => [['name' => 'spryker-feature/example', 'version' => '202610.0', 'require' => ['spryker/governed-gui' => '^2.0.0']]], 'packages-dev' => []]) . "\n");
write_file($unpin . '/composer.json', json_encode(['require' => ['spryker/governed-gui' => '^1.0.0', 'spryker/example-gui' => '^1.3.0']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
[$unpinCode, $unpinOut] = run_script('unpin-feature-driven-modules.php', ['--match=gui', '--dry-run'], $unpin, $unpin . '/.state');
check('unpin-feature-driven-modules: a matching root pin no feature governs is listed apart and stays', $unpinCode === 0 && str_contains($unpinOut, '1 feature-governed module pin(s) matched') && str_contains($unpinOut, '1 matching root pin(s) no spryker-feature package governs') && str_contains($unpinOut, 'spryker/example-gui'));

$featureBumps = $tmp . '/feature-bumps';
$featureLock = static fn (array $versions): string => json_encode(['packages' => array_map(static fn (string $n, string $v): array => ['name' => $n, 'version' => $v, 'type' => str_starts_with($n, 'spryker-feature/') ? 'metapackage' : 'library'], array_keys($versions), array_values($versions))]) . "\n";
write_file($featureBumps . '/composer.json', "{}\n");
write_file($featureBumps . '/.state/composer.lock.before', $featureLock(['spryker-feature/example' => '202512.0', 'spryker/foo-bar' => '1.4.0']));
write_file($featureBumps . '/composer.lock', $featureLock(['spryker-feature/example' => '202610.0', 'spryker/foo-bar' => '2.0.0']));
[$featureCode, $featureOut] = run_script('list-major-bumps.php', [], $featureBumps, $featureBumps . '/.state');
$featureReport = json_decode((string)file_get_contents($featureBumps . '/.state/lock-diff-report.json'), true);
check('list-major-bumps: a spryker-feature release step is a feature release, not a MAJOR', $featureCode === 1 && str_contains($featureOut, 'FOUND major 1,') && str_contains($featureOut, 'feature releases 1') && !str_contains($featureOut, 'MAJOR spryker-feature/') && array_column($featureReport['featureReleases'] ?? [], 'package') === ['spryker-feature/example'] && array_column($featureReport['major'] ?? [], 'package') === ['spryker/foo-bar']);

// The Phase 0.5 recipe copies every file coverage-gaps.php needs: run exactly its mkdir and cp lines.
foreach (['SKILL.md', 'README.md'] as $doc) {
    $recipeDir = $tmp . '/recipe-' . $doc;
    write_file($recipeDir . '/composer.json', "{}\n");
    mkdir($recipeDir . '/src/Pyz', 0777, true);
    preg_match('/```bash\n((?:(?!```).)*coverage-gaps\.php --section(?:(?!```).)*)```/s', (string)file_get_contents(SCRIPT_DIR . '/../' . $doc), $recipe);
    $steps = 0;
    foreach (explode("\n", $recipe[1] ?? '') as $line) {
        $words = preg_split('/\s+/', trim($line));
        if (($words[0] ?? '') === 'mkdir' && ($words[1] ?? '') === '-p') {
            mkdir($recipeDir . '/' . $words[2], 0777, true);
        } elseif (($words[0] ?? '') === 'cp') {
            $target = $recipeDir . '/' . array_pop($words);
            foreach (array_slice($words, 1) as $source) {
                $steps += (int)copy(str_replace('$UP', SCRIPT_DIR, $source), $target . basename($source));
            }
        }
    }
    $recipeRun = proc_open([PHP_BINARY, $recipeDir . '/.spryker-upgrade/coverage-gaps/coverage-gaps.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $recipePipes, $recipeDir, array_merge(getenv(), ['SPRYKER_PROJECT_ROOT' => $recipeDir]));
    $recipeOut = stream_get_contents($recipePipes[1]) . stream_get_contents($recipePipes[2]);
    fclose($recipePipes[1]);
    fclose($recipePipes[2]);
    proc_close($recipeRun);
    check("coverage-gaps recipe in $doc: the copied script loads its files and reaches the requirements check", $steps >= 3 && str_contains($recipeOut, 'requirements not met') && !str_contains($recipeOut, 'Failed to open stream'));
}

$cleanup = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cleanup as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

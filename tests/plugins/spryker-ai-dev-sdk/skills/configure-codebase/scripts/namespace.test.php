<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/configure-codebase/scripts';

/** Zero-dependency tests for namespace.php: a fixture project per case. No Docker, no network, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/configure-codebase/scripts/namespace.test.php */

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

const FIXTURE_PROJECT = __DIR__ . '/fixtures/namespace/project';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

function project(string $name): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    copy_tree(FIXTURE_PROJECT, $dir);

    return $dir;
}

/** A clone that ships another namespace: every Pyz of the fixture, in paths and contents, becomes $shipped. */
function project_shipping(string $name, string $shipped): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FIXTURE_PROJECT, FilesystemIterator::SKIP_DOTS)) as $file) {
        $target = $dir . '/' . str_replace('Pyz', $shipped, substr($file->getPathname(), strlen(FIXTURE_PROJECT) + 1));
        @mkdir(dirname($target), 0777, true);
        file_put_contents($target, str_replace('Pyz', $shipped, (string) file_get_contents($file->getPathname())));
    }

    return $dir;
}

/** @return array{0: int, 1: string} */
function run(string $project, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/namespace.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, ['PATH' => (string) getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/** @return array<string, string> path => content of every file */
function snapshot(string $dir): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $rel = substr($file->getPathname(), strlen($dir) + 1);
        if (!str_starts_with($rel, '.ai-dev/')) {
            $files[$rel] = (string) file_get_contents($file->getPathname());
        }
    }
    ksort($files);

    return $files;
}

function parses(string $code): bool
{
    try {
        PhpToken::tokenize($code, TOKEN_PARSE);

        return true;
    } catch (ParseError) {
        return false;
    }
}

$tmp = sys_get_temp_dir() . '/namespace_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

// --- usage and namespace ---
$p = project('usage');
[$exit, $out] = run($p, ['--help']);
check('--help exits 0 and names the three modes', $exit === 0 && str_contains($out, 'register') && str_contains($out, 'seed') && str_contains($out, 'check') && str_contains($out, 'Exit codes'));
[$exit, $out] = run($p, ['nonsense']);
check('unknown mode exits 2 and names the valid modes', $exit === 2 && str_contains($out, 'register, seed, check'));
[$exit, $out] = run($p, ['register', '--dry-run']);
check('unknown argument exits 2 and names the valid flags', $exit === 2 && str_contains($out, '--namespace <Ns>') && str_contains($out, '--plan'));
[$exit, $out] = run($p, ['check', '--namespace', 'Acme', '--plan']);
check('--plan with check exits 2: check writes nothing to the project anyway', $exit === 2 && str_contains($out, '--plan'));
[$exit, $out] = run($p, ['register']);
check('no --namespace and no state file exits 2', $exit === 2 && str_contains($out, 'project-setup.md'));
[$exit, $out] = run($p, ['register', '--namespace', 'acme']);
check('a namespace that is not CamelCase exits 2', $exit === 2 && str_contains($out, 'CamelCase'));
[$exit, $out] = run($p, ['register', '--namespace', 'SprykerShop']);
check('a core namespace exits 2', $exit === 2 && str_contains($out, 'collides'));
[$exit] = run($p, ['register', '--namespace', 'Pyz']);
check('Pyz exits 2', $exit === 2);
mkdir($p . '/.ai-dev');
file_put_contents($p . '/.ai-dev/project-setup.md', "run_mode: autonomous\nnamespace: { mode: keep-shipped, name: Demo }\n");
$before = snapshot($p);
[$exit, $out] = run($p, ['register']);
check('keep-shipped: skip line with the shipped name, exit 0, nothing written', $exit === 0 && str_contains($out, 'skipped (keep-shipped: Demo)') && snapshot($p) === $before);
file_put_contents($p . '/.ai-dev/project-setup.md', "namespace: { mode: keep-pyz, name: Pyz }\n");
[$exit, $out] = run($p, ['check']);
check('the keep-pyz alias skips too', $exit === 0 && str_contains($out, 'keep-shipped: Pyz'));

// --- check before anything: every gap is a finding ---
$p = project('check-before');
$before = snapshot($p);
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('check on an untouched clone: findings, exit 1', $exit === 1 && str_contains($out, 'finding(s) for Acme'));
check('check names the overlay that clobbers the base file', str_contains($out, "config/Shared/config_default-docker.dev.php:7 GlueBackendApiApplicationConstants::PROJECT_NAMESPACES = ['Pyz'] — Acme is not first"));
check('check output stays within the line limit', count(array_filter(explode("\n", $out))) <= 12);
check('check writes nothing but its detail file', snapshot($p) === $before && is_file($p . '/.ai-dev/configure-codebase/check.md'));
$detail = (string) file_get_contents($p . '/.ai-dev/configure-codebase/check.md');
check('the detail file names the API Platform, autoload, seed, store helper and test-autoload gaps', str_contains($detail, "lacks 'src/Acme'") && str_contains($detail, 'no autoload psr-4') && str_contains($detail, 'no seed module') && str_contains($detail, 'core StoreDependencyHelper') && str_contains($detail, "no 'AcmeTest' branch"));
check('the detail file lists every pinned suite and every suite on the core helper', str_contains($detail, "projectNamespaces does not start with 'Acme': tests/PyzTest/Zed/Cart/codeception.yml") && str_contains($detail, 'core StoreDependencyHelper enabled: tests/PyzTest/Zed/Cart/codeception.yml'));

// --- register ---
$p = project('register');
mkdir($p . '/.ai-dev');
file_put_contents($p . '/.ai-dev/project-setup.md', "namespace: { mode: custom, name: Acme }\n");
[$exit, $out] = run($p, ['register']);
check('register reads the namespace from the state file, exit 0', $exit === 0 && str_contains($out, 'register: Acme registered'));
$base = (string) file_get_contents($p . '/config/Shared/config_default.php');
check('base file: PROJECT_NAMESPACE = Acme', str_contains($base, "\$config[KernelConstants::PROJECT_NAMESPACE] = 'Acme';"));
check('base file: both lists become Acme, Pyz in the multi-line shape', substr_count($base, "PROJECT_NAMESPACES] = [\n    'Acme',\n    'Pyz',\n];") === 2);
check('base file: CORE_NAMESPACES untouched', str_contains($base, "CORE_NAMESPACES] = [\n    'SprykerShop',\n    'Spryker',\n];"));
check('docker.dev overlay patched', str_contains((string) file_get_contents($p . '/config/Shared/config_default-docker.dev.php'), "PROJECT_NAMESPACES] = [\n    'Acme',\n    'Pyz',\n];"));
check('ci overlay patched in its one-line shape', str_contains((string) file_get_contents($p . '/config/Shared/config_default-ci.php'), "PROJECT_NAMESPACES] = ['Acme', 'Pyz'];"));
check('an overlay with no assignment is untouched', file_get_contents($p . '/config/Shared/config_default-staging.php') === file_get_contents(FIXTURE_PROJECT . '/config/Shared/config_default-staging.php'));
check('the edited config files parse', parses($base) && parses((string) file_get_contents($p . '/config/Shared/config_default-ci.php')));
$api = (string) file_get_contents($p . '/config/GlueStorefront/packages/spryker_api_platform.php');
check("API Platform: 'src/Acme' after 'src/Pyz', vendor paths kept", str_contains($api, "        'src/Pyz',\n        'src/Acme',\n        'vendor/spryker',") && parses($api));
$composer = json_decode((string) file_get_contents($p . '/composer.json'), true);
check('composer.json: autoload and autoload-dev added, Pyz kept', ($composer['autoload']['psr-4']['Acme\\'] ?? null) === 'src/Acme/' && ($composer['autoload-dev']['psr-4']['AcmeTest\\'] ?? null) === 'tests/AcmeTest/' && ($composer['autoload']['psr-4']['Pyz\\'] ?? null) === 'src/Pyz/');
check('composer.json: an empty object stays an object', str_contains((string) file_get_contents($p . '/composer.json'), '"extra": {}'));
check('skeletons: src layers, Translator/data and test layers', is_file($p . '/src/Acme/Zed/Translator/data/.gitkeep') && is_file($p . '/src/Acme/Client/.gitkeep') && is_file($p . '/tests/AcmeTest/Shared/.gitkeep') && !is_file($p . '/src/Acme/Zed/.gitkeep'));
$after = snapshot($p);
[$exit, $out] = run($p, ['register']);
check('a second register changes nothing, exit 0', $exit === 0 && snapshot($p) === $after);

$p = project('register-manual');
file_put_contents($p . '/config/Shared/config_default-ci.php', "<?php\n\n\$config[GlueBackendApiApplicationConstants::PROJECT_NAMESPACES] = \$config[KernelConstants::PROJECT_NAMESPACES];\n");
$composerText = (string) file_get_contents($p . '/composer.json');
file_put_contents($p . '/composer.json', str_replace('"spryker/kernel": "^3.80.0"', '"spryker/kernel":"^3.80.0"', $composerText));
$composerBefore = (string) file_get_contents($p . '/composer.json');
[$exit, $out] = run($p, ['register', '--namespace', 'Acme']);
check('a non-literal assignment is left for a hand edit, exit 1', $exit === 1 && str_contains($out, 'config_default-ci.php:3 GlueBackendApiApplicationConstants::PROJECT_NAMESPACES is not a literal'));
check('composer.json in another format is not rewritten; the entries are named', file_get_contents($p . '/composer.json') === $composerBefore && str_contains($out, "not in Composer's own format") && str_contains((string) file_get_contents($p . '/.ai-dev/configure-codebase/register.md'), 'autoload.psr-4 "Acme\\\\": "src/Acme/"'));
check('the other files are still patched', str_contains((string) file_get_contents($p . '/config/Shared/config_default.php'), "'Acme',"));

// --- seed ---
$p = project('seed');
run($p, ['register', '--namespace', 'Acme']);
[$exit, $out] = run($p, ['seed', '--namespace', 'Acme']);
check('seed writes the three files and patches every config, exit 0', $exit === 0 && str_contains($out, 'written: codeception.yml, Example/ExampleCest.php, Example/ProjectNamespaceCest.php') && str_contains($out, '3 config(s)'));
$seed = $p . '/tests/AcmeTest/Shared/Example';
$yml = (string) file_get_contents($seed . '/codeception.yml');
check('seed codeception.yml: namespace and projectNamespaces Acme, Pyz', str_contains($yml, 'namespace: AcmeTest\\Shared\\Example') && str_contains($yml, "projectNamespaces: ['Acme', 'Pyz']"));
$cest = (string) file_get_contents($seed . '/Example/ProjectNamespaceCest.php');
check('seed cests: namespace substituted, they parse, no placeholder left', parses($cest) && parses((string) file_get_contents($seed . '/Example/ExampleCest.php')) && str_contains($cest, 'namespace AcmeTest\\Shared\\Example\\Example;') && !str_contains($cest . $yml, '{{NS}}'));
check('seed cests: assertions through the actor, group annotations', str_contains($cest, "\$i->assertSame('src/Acme/'") && !str_contains($cest, 'Assert::') && str_contains($cest, '@group AcmeTest'));
$root = (string) file_get_contents($p . '/codeception.yml');
check('root include: AcmeTest line added before the PyzTest line', str_contains($root, "    - tests/AcmeTest/*/*\n    - tests/PyzTest/*/*"));
check('root whitelist: inline list keeps both', str_contains($root, "whitelist: { include: ['src/Acme/*.php', 'src/Pyz/*.php'] }"));
check('aggregate config: relative include added', str_contains((string) file_get_contents($p . '/tests/codeception.acceptance.yml'), "    - AcmeTest/*/*\n    - PyzTest/*/*"));
check('aggregate config: a block whitelist gets a sibling line', str_contains((string) file_get_contents($p . '/tests/codeception.ci.functional.yml'), "            - 'src/Acme/*.php'\n            - 'src/Pyz/*.php'"));
$after = snapshot($p);
[$exit] = run($p, ['seed', '--namespace', 'Acme']);
check('a second seed changes nothing', $exit === 0 && snapshot($p) === $after);
file_put_contents($seed . '/Example/ExampleCest.php', "<?php\n// edited by the team\n");
[$exit, $out] = run($p, ['seed', '--namespace', 'Acme']);
check('an edited seed file is kept', file_get_contents($seed . '/Example/ExampleCest.php') === "<?php\n// edited by the team\n" && str_contains((string) file_get_contents($p . '/.ai-dev/configure-codebase/seed.md'), 'kept: tests/AcmeTest/Shared/Example/Example/ExampleCest.php'));
check('a kept seed file with other content is named in the output, exit 1', $exit === 1 && str_contains($out, 'kept: tests/AcmeTest/Shared/Example/Example/ExampleCest.php'));

$p = project('seed-no-module');
$templates = SCRIPT_DIR . '/../templates/seed';
check('the templates exist next to the script', is_file($templates . '/codeception.yml.tpl') && is_file($templates . '/ExampleCest.php.tpl') && is_file($templates . '/ProjectNamespaceCest.php.tpl'));
mkdir($p . '/tests/AcmeTest/Shared', 0777, true);
file_put_contents($p . '/tests/AcmeTest/Shared/Example', 'not a folder');
$rootBefore = (string) file_get_contents($p . '/codeception.yml');
[$exit, $out] = run($p, ['seed', '--namespace', 'Acme']);
check('no module under tests/AcmeTest/*/*: no include line, exit 1', $exit === 1 && file_get_contents($p . '/codeception.yml') === $rootBefore && str_contains($out, 'no include line added') && str_contains($out, 'could not write') && !str_contains($out, 'Warning'));

// --- check after register and seed ---
$p = project('check-after');
run($p, ['register', '--namespace', 'Acme']);
run($p, ['seed', '--namespace', 'Acme']);
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('after register and seed: only the hand edits are left', $exit === 1 && str_contains($out, '3 finding(s)') && str_contains($out, 'projectNamespaces list') && str_contains($out, 'core StoreDependencyHelper') && str_contains($out, "'AcmeTest' branch"));
$cart = $p . '/tests/PyzTest/Zed/Cart/codeception.yml';
file_put_contents($cart, str_replace(["projectNamespaces: ['Pyz']", '\\SprykerTest\\Shared\\Store\\Helper\\StoreDependencyHelper'], ["projectNamespaces: ['Acme', 'Pyz']", '\\PyzTest\\Shared\\Store\\Helper\\StoreDependencyHelper'], (string) file_get_contents($cart)));
file_put_contents($p . '/test-autoload.php', str_replace("=== 'PyzTest'", "=== 'PyzTest' || \$classNameParts[0] === 'AcmeTest'", (string) file_get_contents($p . '/test-autoload.php')));
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('a repointed suite without the project helper file is a finding', $exit === 1 && str_contains($out, 'StoreDependencyHelper.php is absent'));
mkdir($p . '/tests/PyzTest/Shared/Store/_support/Helper', 0777, true);
file_put_contents($p . '/tests/PyzTest/Shared/Store/_support/Helper/StoreDependencyHelper.php', "<?php\n");
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('everything in place: no finding, exit 0', $exit === 0 && str_contains($out, 'check: Acme — no finding'));
file_put_contents($p . '/tests/codeception.acceptance.yml', str_replace("    - PyzTest/*/*\n", '', (string) file_get_contents($p . '/tests/codeception.acceptance.yml')));
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('an include that replaced PyzTest instead of adding is a finding', $exit === 1 && str_contains($out, 'tests/codeception.acceptance.yml: no include PyzTest/*/*'));

$p = project('check-empty-include');
file_put_contents($p . '/codeception.yml', str_replace('    - tests/PyzTest/*/*', "    - tests/AcmeTest/*/*\n    - tests/PyzTest/*/*", (string) file_get_contents($p . '/codeception.yml')));
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('an include with no module under it is named as the project-wide stop', $exit === 1 && str_contains((string) file_get_contents($p . '/.ai-dev/configure-codebase/check.md'), 'codecept stops for the whole project'));
file_put_contents($p . '/tsconfig.base.json', "{\n    // a comment\n    \"include\": []\n}\n");
[$exit] = run($p, ['check', '--namespace', 'Acme']);
check('a tsconfig that does not parse as JSON is a finding', str_contains((string) file_get_contents($p . '/.ai-dev/configure-codebase/check.md'), 'tsconfig.base.json does not parse as JSON'));

// --- --plan: prints what register and seed would do, writes nothing ---
$p = project('plan');
$before = snapshot($p);
[$exit, $out] = run($p, ['register', '--namespace', 'Acme', '--plan']);
check('register --plan: the planned edits, exit 1, nothing written (no detail file either)', $exit === 1 && str_contains($out, 'plan:') && str_contains($out, 'config_default-docker.dev.php:7 GlueBackendApiApplicationConstants::PROJECT_NAMESPACES') && str_contains($out, 'composer.json autoload: to change') && snapshot($p) === $before && !is_dir($p . '/.ai-dev') && !is_dir($p . '/src/Acme'));
[$exit, $out] = run($p, ['seed', '--namespace', 'Acme', '--plan']);
check('seed --plan: the seed files and the include lines it would add, exit 1, nothing written', $exit === 1 && str_contains($out, 'to write: codeception.yml, Example/ExampleCest.php, Example/ProjectNamespaceCest.php') && str_contains($out, 'to change: codeception.yml, tests/codeception.acceptance.yml, tests/codeception.ci.functional.yml') && !str_contains($out, 'no include line added') && snapshot($p) === $before && !is_dir($p . '/.ai-dev'));
run($p, ['register', '--namespace', 'Acme']);
run($p, ['seed', '--namespace', 'Acme']);
$after = snapshot($p);
[$exit, $out] = run($p, ['register', '--namespace', 'Acme', '--plan']);
[$exit2, $out2] = run($p, ['seed', '--namespace', 'Acme', '--plan']);
check('--plan after register and seed: nothing to do, exit 0, nothing written', $exit === 0 && $exit2 === 0 && snapshot($p) === $after);

// --- a clone that ships another namespace than Pyz ---
$p = project_shipping('shipped-demo', 'Demo');
[$exit, $out] = run($p, ['register', '--namespace', 'Demo']);
check('the shipped namespace is refused as the custom one, exit 2', $exit === 2 && str_contains($out, 'shipped'));
[$exit, $out] = run($p, ['register', '--namespace', 'Acme']);
$base = (string) file_get_contents($p . '/config/Shared/config_default.php');
check('register on a Demo clone: Acme first, Demo kept, no Pyz', $exit === 0 && substr_count($base, "PROJECT_NAMESPACES] = [\n    'Acme',\n    'Demo',\n];") === 2 && !str_contains($base, 'Pyz'));
check("register on a Demo clone: 'src/Acme' after 'src/Demo'", str_contains((string) file_get_contents($p . '/config/GlueStorefront/packages/spryker_api_platform.php'), "        'src/Demo',\n        'src/Acme',\n"));
[$exit, $out] = run($p, ['seed', '--namespace', 'Acme']);
check('seed on a Demo clone: every config patched next to the DemoTest and src/Demo entries, exit 0', $exit === 0 && str_contains((string) file_get_contents($p . '/codeception.yml'), "    - tests/AcmeTest/*/*\n    - tests/DemoTest/*/*") && str_contains((string) file_get_contents($p . '/codeception.yml'), "['src/Acme/*.php', 'src/Demo/*.php']") && str_contains((string) file_get_contents($p . '/tests/codeception.ci.functional.yml'), "            - 'src/Acme/*.php'\n            - 'src/Demo/*.php'"));
$yml = (string) file_get_contents($p . '/tests/AcmeTest/Shared/Example/codeception.yml');
check('seed on a Demo clone: the seed module names Demo, not Pyz', str_contains($yml, "projectNamespaces: ['Acme', 'Demo']") && str_contains($yml, '\\DemoTest\\Shared\\Testify\\Helper\\Environment') && !str_contains($yml . (string) file_get_contents($p . '/tests/AcmeTest/Shared/Example/Example/ProjectNamespaceCest.php'), 'Pyz'));
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check("check on a Demo clone: the hand edits name ['Acme', 'Demo'], no Pyz finding", $exit === 1 && str_contains($out, '3 finding(s)') && str_contains($out, "set ['Acme', 'Demo']") && !str_contains($out, 'Pyz'));
$cart = $p . '/tests/DemoTest/Zed/Cart/codeception.yml';
file_put_contents($cart, str_replace(["projectNamespaces: ['Demo']", '\\SprykerTest\\Shared\\Store\\Helper\\StoreDependencyHelper'], ["projectNamespaces: ['Acme', 'Demo']", '\\DemoTest\\Shared\\Store\\Helper\\StoreDependencyHelper'], (string) file_get_contents($cart)));
file_put_contents($p . '/test-autoload.php', str_replace("=== 'DemoTest'", "=== 'DemoTest' || \$classNameParts[0] === 'AcmeTest'", (string) file_get_contents($p . '/test-autoload.php')));
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('check on a Demo clone: the project store helper is looked for under tests/DemoTest', $exit === 1 && str_contains($out, 'tests/DemoTest/Shared/Store/_support/Helper/StoreDependencyHelper.php is absent'));
mkdir($p . '/tests/DemoTest/Shared/Store/_support/Helper', 0777, true);
file_put_contents($p . '/tests/DemoTest/Shared/Store/_support/Helper/StoreDependencyHelper.php', "<?php\n");
[$exit, $out] = run($p, ['check', '--namespace', 'Acme']);
check('check on a Demo clone with every edit in place: no finding, exit 0', $exit === 0 && str_contains($out, 'check: Acme — no finding') && !is_dir($p . '/tests/PyzTest') && !is_dir($p . '/src/Pyz'));

// --- writes stay inside the project ---
check('nothing is written outside the case folders', array_values(array_diff(scandir($tmp) ?: [], ['.', '..'])) === ['check-after', 'check-before', 'check-empty-include', 'plan', 'register', 'register-manual', 'seed', 'seed-no-module', 'shipped-demo', 'usage']);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

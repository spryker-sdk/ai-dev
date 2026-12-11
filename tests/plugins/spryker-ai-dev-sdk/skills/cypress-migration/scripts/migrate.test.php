<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/cypress-migration/scripts';

/** Zero-dependency tests for migrate.php: a fixture project and a fixture clone per case, every git call replaced by a JSON file. No Docker, no network, no npm, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/cypress-migration/scripts/migrate.test.php */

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

const FIXTURES = __DIR__ . '/fixtures/migrate';
const SECRET = 'FixtureSecret#1';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

function project(string $case): string
{
    global $tmp;
    $dir = $tmp . '/' . $case . '/project';
    copy_tree(FIXTURES . '/project', $dir);
    copy(FIXTURES . '/composer.lock.json', $dir . '/composer.lock');
    copy(FIXTURES . '/gitignore.txt', $dir . '/.gitignore');

    return $dir;
}

/** A clone of the reference repository, with a .git folder and node_modules that must not be copied. */
function source(string $case): string
{
    global $tmp;
    $dir = $tmp . '/' . $case . '/clone';
    copy_tree(FIXTURES . '/source', $dir);
    @mkdir($dir . '/tests/cypress-boilerplate/.git', 0777, true);
    file_put_contents($dir . '/tests/cypress-boilerplate/.git/HEAD', "ref: refs/heads/master\n");
    @mkdir($dir . '/tests/cypress-boilerplate/node_modules/cypress', 0777, true);
    file_put_contents($dir . '/tests/cypress-boilerplate/node_modules/cypress/index.js', "module.exports = {}\n");

    return $dir;
}

/** @return array{0: int, 1: string} */
function run(string $project, array $args, array $git = [], bool $testMode = true): array
{
    $file = dirname($project) . '/git-probes.json';
    $git += ['status' => ['out' => "!! tests/cypress-tests/\n"], 'check-ignore' => ['exit' => 1, 'out' => ''], 'ls-files' => ['out' => ''], 'ls-files-ignored' => ['out' => '']];
    file_put_contents($file, json_encode($git));
    $env = ['PATH' => (string) getenv('PATH'), 'SPRYKER_CYPRESS_MIGRATION_PROBES' => $file] + ($testMode ? ['AIDEV_HOOK_TEST' => '1'] : []);
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/migrate.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

function lines(string $output): int
{
    return count(array_filter(explode("\n", $output), static fn (string $l): bool => $l !== ''));
}

$tmp = sys_get_temp_dir() . '/cypress_migrate_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

// --- the script never runs composer or npm, and git only through the seam ---
$source = (string) file_get_contents(SCRIPT_DIR . '/migrate.php');
check('no composer, npm or npx process in the script', preg_match("/proc_open\\(\\s*\\[?\\s*'(composer|npm|npx)'/", $source) === 0 && substr_count($source, 'proc_open(') === 1);
preg_match_all("/cm_git\\('([a-z-]+)', (?:array_merge\\()?\\['([a-z-]+)'/", $source, $calls, PREG_SET_ORDER);
$gitCommands = array_values(array_unique(array_map(static fn (array $c): string => $c[2], $calls)));
sort($gitCommands);
check('git calls: status, check-ignore, ls-files and the explicit clone only', $gitCommands === ['check-ignore', 'clone', 'ls-files', 'status']);

// --- usage ---
$p = project('usage');
[$exit, $out] = run($p, ['--help']);
check('--help exits 0 and names every mode', $exit === 0 && str_contains($out, 'render-skill') && str_contains($out, 'Exit codes'));
[$exit] = run($p, ['nonsense']);
check('unknown mode exits 2', $exit === 2);
[$exit, $out] = run($p, ['vendor']);
check('vendor without --from or --clone exits 2', $exit === 2 && str_contains($out, '--from'));
[$exit] = run($p, ['render-skill', '--harness', 'claude']);
check('render-skill without --locator and --ci-jobs exits 2', $exit === 2);

// --- scope ---
$p = project('scope');
[$exit, $out] = run($p, ['scope']);
check('scope finds both packages in require-dev, exit 1', $exit === 1 && str_contains($out, 'require-dev.spryker/cypress-tests, require-dev.spryker/robotframework-suite-tests'));
check('scope: no vendor/ means pre-boot, the lock lists them', str_contains($out, 'no vendor/ (pre-boot') && str_contains($out, 'composer.lock lists them'));
mkdir($p . '/tests/cypress-tests', 0777, true);
[$exit, $out] = run($p, ['scope']);
check('an ignored installer dir is a stale artifact: remove-dir lists it, the developer decides', str_contains($out, 'tests/cypress-tests/ untracked and ignored — a stale build artifact: php migrate.php remove-dir --path tests/cypress-tests lists its files; ask the developer before --confirmed'));
[$exit, $out] = run($p, ['scope'], [], false);
check('without AIDEV_HOOK_TEST=1 the probe file is ignored: real git runs', str_contains($out, 'tests/cypress-tests/ git state not read'));
[$exit, $out] = run($p, ['scope'], ['status' => ['out' => '']]);
check('a tracked installer dir: investigate', str_contains($out, 'tests/cypress-tests/ tracked — investigate'));
check('residue: the robot config file and the banner, the kept jobs not', str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/scope.md'), 'residue: config/install/docker.robot.ci.acceptance.yml') && str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/scope.md'), 'REMOVE FOR PROJECT') && !str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/scope.md'), 'cypress-quality-gate'));
check('.gitignore: the two suite lines are candidates, the boilerplate line is not', str_contains($out, '.gitignore:3 /tests/cypress-tests') && str_contains($out, '.gitignore:4 /.robot') && !str_contains($out, 'node_modules'));
check('locators: data-qa in use is the choice', str_contains($out, 'data-qa 1, ') && str_contains($out, '— use data-qa'));
check('scope output stays within the line limit', lines($out) <= 12);
file_put_contents($p . '/.gitignore', "# ✅ Å build output\n" . (string) file_get_contents($p . '/.gitignore'));
[$exit, $out] = run($p, ['scope']);
check('a UTF-8 character with byte 0x85 (✅, Å) does not split a line: the .gitignore line numbers stay right', str_contains($out, '.gitignore:4 /tests/cypress-tests') && str_contains($out, '.gitignore:5 /.robot'));
unlink($p . '/src/Pyz/Yves/CartPage/Theme/default/views/cart/cart.twig');
[$exit, $out] = run($p, ['scope']);
check('no locator in use: data-qa default, confirm with the person', str_contains($out, 'none in use: data-qa is the default; confirm it with the person'));

// --- composer ---
$p = project('composer');
$before = (string) file_get_contents($p . '/composer.json');
[$exit, $out] = run($p, ['composer']);
check('composer without --write: plan only, exit 1, nothing written', $exit === 1 && str_contains($out, '7 change(s) planned') && file_get_contents($p . '/composer.json') === $before);
[$exit, $out] = run($p, ['composer', '--write']);
$composer = json_decode((string) file_get_contents($p . '/composer.json'), true);
check('--write removes both require-dev entries, keeps the others', !isset($composer['require-dev']['spryker/cypress-tests']) && !isset($composer['require-dev']['spryker/robotframework-suite-tests']) && isset($composer['require-dev']['spryker/code-sniffer']));
check('--write removes the two git repositories, keeps the other one', count($composer['repositories']) === 1 && $composer['repositories'][0]['url'] === 'https://code.example.com/packages');
check('--write drops the path of only our package and keeps a shared path', !isset($composer['extra']['installer-paths']['tests/cypress-tests/']) && $composer['extra']['installer-paths']['tools/shared/'] === ['acme/tooling']);
check('--write removes the installer type no other package uses', !isset($composer['extra']['installer-types']));
check('--write keeps Composer formatting', file_get_contents($p . '/composer.json') === json_encode(json_decode((string) file_get_contents($p . '/composer.json')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
check('pre-boot: no sync command to run now', $exit === 0 && str_contains($out, "the first boot's composer install syncs"));
[$exit, $out] = run($p, ['composer', '--write']);
check('a second run: nothing left, exit 0', $exit === 0 && str_contains($out, 'nothing of the two packages left'));

$p = project('composer-standalone');
mkdir($p . '/vendor/spryker/cypress-tests', 0777, true);
$lock = json_decode((string) file_get_contents($p . '/composer.lock'), true);
$lock['packages-dev'][] = ['name' => 'acme/other-test', 'version' => '1.0.0', 'type' => 'spryker-test'];
file_put_contents($p . '/composer.lock', json_encode($lock));
[$exit, $out] = run($p, ['composer', '--write']);
$composer = json_decode((string) file_get_contents($p . '/composer.json'), true);
check('standalone: the sync commands are printed, not run', str_contains($out, 'composer update --lock, then composer install'));
check('standalone: the sync is a pending step, so --write exits 1', $exit === 1);
check('an installer type another package uses is kept', ($composer['extra']['installer-types'] ?? []) === ['spryker-test'] && str_contains($out, 'keep extra.installer-types "spryker-test"'));
[$exit, $out] = run($p, ['composer', '--write']);
check('standalone, a second run: the sync is still pending while vendor/ holds a package, exit 1', $exit === 1 && str_contains($out, 'nothing of the two packages left') && str_contains($out, 'composer update --lock, then composer install'));
exec('rm -rf ' . escapeshellarg($p . '/vendor/spryker'));
$lock['packages-dev'] = array_values(array_filter($lock['packages-dev'], static fn (array $l): bool => !str_starts_with($l['name'], 'spryker/cypress') && !str_starts_with($l['name'], 'spryker/robot')));
file_put_contents($p . '/composer.lock', json_encode($lock));
[$exit, $out] = run($p, ['composer', '--write']);
check('standalone, after the sync: nothing left, exit 0', $exit === 0 && !str_contains($out, 'composer update'));

$p = project('composer-format');
file_put_contents($p . '/composer.json', str_replace('"spryker/kernel": "^3.80.0"', '"spryker/kernel":"^3.80.0"', (string) file_get_contents($p . '/composer.json')));
$before = (string) file_get_contents($p . '/composer.json');
[$exit, $out] = run($p, ['composer', '--write']);
check("composer.json in another format: refused, the changes listed", $exit === 1 && file_get_contents($p . '/composer.json') === $before && str_contains($out, "not in Composer's own format") && str_contains($out, 'remove repositories[1]'));

// --- remove-dir ---
$p = project('remove-dir');
$left = $p . '/tests/cypress-tests';
mkdir($left . '/node_modules/x', 0777, true);
file_put_contents($left . '/package.json', "{}\n");
file_put_contents($left . '/node_modules/x/index.js', "\n");
@mkdir(dirname($p) . '/outside-target', 0777, true);
file_put_contents(dirname($p) . '/outside-target/keep.txt', "keep\n");
symlink(dirname($p) . '/outside-target', $left . '/linked');
$ignoredProbe = ['ls-files-ignored' => ['out' => "tests/cypress-tests/node_modules/x/index.js\0"]];
[$exit, $out] = run($p, ['remove-dir', '--path', 'tests/cypress-tests'], $ignoredProbe);
check('remove-dir without --confirmed: lists the files with their git state, deletes nothing, exit 1', $exit === 1 && str_contains($out, 'tests/cypress-tests/ holds 3 file(s), none tracked: 2 untracked, 1 ignored — nothing deleted') && str_contains($out, 'ignored: tests/cypress-tests/node_modules/x/index.js') && str_contains($out, 'untracked: tests/cypress-tests/package.json') && is_file($left . '/package.json'));
check('remove-dir asks for the developer\'s yes before --confirmed', str_contains($out, 'show the list to the developer and ask; after a yes: php migrate.php remove-dir --path tests/cypress-tests --confirmed'));
[$exit, $out] = run($p, ['remove-dir', '--path', 'tests/cypress-tests', '--confirmed'], ['ls-files' => ['out' => "tests/cypress-tests/package.json\0"]]);
check('a folder with a tracked file is refused, even with --confirmed', $exit === 1 && str_contains($out, 'tracked file(s)') && is_file($left . '/package.json'));
[$exit, $out] = run($p, ['remove-dir', '--path', 'tests/cypress-tests', '--confirmed'], ['ls-files' => ['exit' => 128, 'out' => 'fatal: not a git repository']]);
check('git state not read: nothing deleted', $exit === 1 && str_contains($out, 'git state not read') && is_file($left . '/package.json'));
[$exit] = run($p, ['remove-dir', '--path', '../outside-target', '--confirmed']);
check('--path outside the project: exit 2, nothing deleted', $exit === 2 && is_file(dirname($p) . '/outside-target/keep.txt'));
[$exit] = run($p, ['remove-dir', '--path', 'tests/cypress-tests/linked', '--confirmed']);
check('--path that is a symlink: exit 2, nothing deleted', $exit === 2 && is_file(dirname($p) . '/outside-target/keep.txt'));
[$exit, $out] = run($p, ['remove-dir', '--path', 'tests/cypress-tests', '--confirmed'], $ignoredProbe);
clearstatcache();
check('--confirmed deletes the folder; a symlink inside is removed, not followed', $exit === 0 && str_contains($out, 'deleted: tests/cypress-tests/ holds 3 file(s)') && !file_exists($left) && is_file(dirname($p) . '/outside-target/keep.txt'));
check('the deleted files stay listed in the detail file', str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/remove-dir.md'), 'untracked: tests/cypress-tests/package.json'));

// --- vendor ---
$p = project('vendor');
$clone = source('vendor');
file_put_contents($clone . '/tests/cypress-boilerplate/run.sh', "#!/bin/sh\n");
chmod($clone . '/tests/cypress-boilerplate/run.sh', 0755);
chmod($clone . '/tests/cypress-boilerplate/package.json', 0640);
[$exit, $out] = run($p, ['vendor', '--from', $clone]);
$dest = $p . '/tests/cypress-boilerplate';
clearstatcache();
check('vendor keeps the file mode: 0755 stays executable, 0640 stays 0640', (@fileperms($dest . '/run.sh') & 0777) === 0755 && (@fileperms($dest . '/package.json') & 0777) === 0640);
check('vendor copies the boilerplate', $exit === 0 && is_file($dest . '/package.json') && is_file($dest . '/.envs/.env.ci') && is_file($dest . '/cypress/e2e/storefront/cart/storefront-cart.cy.ts'));
check('vendor skips .git and node_modules', !is_dir($dest . '/.git') && !is_dir($dest . '/node_modules'));
check('vendor names the next step', str_contains($out, 'php migrate.php check'));
[$exit, $out] = run($p, ['vendor', '--from', $clone]);
check('a non-empty destination is never overwritten', $exit === 1 && str_contains($out, 'exists and is not empty'));
$p = project('vendor-ignored');
[$exit, $out] = run($p, ['vendor', '--from', source('vendor-ignored')], ['check-ignore' => ['exit' => 0, 'out' => ".gitignore:9:/tests/*\ttests/cypress-boilerplate\n"]]);
check('a git-ignored destination is refused', $exit === 1 && str_contains($out, 'is git-ignored') && !is_dir($p . '/tests/cypress-boilerplate'));
$p = project('vendor-installer-path');
[$exit, $out] = run($p, ['vendor', '--from', source('vendor-installer-path'), '--dest', 'tests/cypress-tests']);
check('the installer path of a removed package is refused as destination', $exit === 2 && str_contains($out, 'installer path'));
$p = project('vendor-clone');
[$exit, $out] = run($p, ['vendor', '--clone'], ['clone' => ['out' => "Cloning into '.ai-dev/cypress-migration/b2b-demo-marketplace'...\n"]]);
check('--clone without the folder on the branch: the ls-remote and re-clone commands', $exit === 1 && str_contains($out, 'git ls-remote --heads https://github.com/spryker-shop/b2b-demo-marketplace.git') && str_contains($out, 'add-cypress-boilerplate'));
[$exit, $out] = run($p, ['vendor', '--clone'], ['clone' => ['exit' => 128, 'out' => 'fatal: unable to access']]);
check('a failed clone exits 2', $exit === 2 && str_contains($out, 'git clone failed'));

// --- the destination stays inside the project ---
$p = project('vendor-outside');
[$exit, $out] = run($p, ['vendor', '--from', source('vendor-outside'), '--dest', '../mg-outside/x']);
check('--dest outside the project: exit 2, nothing copied', $exit === 2 && str_contains($out, 'not inside the project') && !file_exists(dirname($p) . '/mg-outside'));
[$exit, $out] = run($p, ['vendor', '--from', source('vendor-outside'), '--dest', dirname($p) . '/mg-abs']);
check('--dest as an absolute path outside: exit 2, nothing copied', $exit === 2 && !file_exists(dirname($p) . '/mg-abs'));
@mkdir(dirname($p) . '/linked-target', 0777, true);
@mkdir($p . '/tests', 0777, true);
symlink(dirname($p) . '/linked-target', $p . '/tests/linked');
[$exit, $out] = run($p, ['vendor', '--from', source('vendor-outside'), '--dest', 'tests/linked/x']);
check('--dest through a symlink to a folder outside: exit 2, nothing copied', $exit === 2 && scandir(dirname($p) . '/linked-target') === ['.', '..']);
[$exit, $out] = run($p, ['vendor', '--from', source('vendor-outside'), '--dest', 'tests/e2e/../cypress-boilerplate']);
check('--dest with .. that stays inside: copied', $exit === 0 && is_file($p . '/tests/cypress-boilerplate/package.json'));

// --- check ---
$p = project('check');
run($p, ['vendor', '--from', source('check')]);
[$exit, $out] = run($p, ['check']);
check('check: findings, exit 1', $exit === 1 && str_contains($out, 'finding(s) in tests/cypress-boilerplate'));
check('check: the reference package name', str_contains($out, "name or description is still the reference's"));
check('check: .env.ci misses PROJECT_LOCATION and PRODUCT_PRICE_ABOVE_THRESHOLD', str_contains($out, '.env.ci: not set: PROJECT_LOCATION, PRODUCT_PRICE_ABOVE_THRESHOLD'));
check('check: a store fact in .envs while the config resolves it', str_contains($out, '.env.ci: sets STORE_NAME'));
check('check: the reference hosts are not in the project deploy files', str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/check.md'), 'host backoffice.eu.spryker.local is in no deploy*.yml'));
check("check: formatDisplayPrice without currencyDisplay 'narrowSymbol'", str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/check.md'), "does not pass currencyDisplay: 'narrowSymbol'") && !str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/check.md'), 'does not read the locale'));
check('check: no CurrencyDataHelper and no enable line', str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/check.md'), 'CurrencyDataHelper: neither'));
check('check: no password value in output or detail', !str_contains($out, SECRET) && !str_contains((string) file_get_contents($p . '/.ai-dev/cypress-migration/check.md'), SECRET));
// Adapt the copy as the skill says, then check again.
$b = $p . '/tests/cypress-boilerplate';
file_put_contents($b . '/package.json', str_replace(['b2b-demo-marketplace-e2e', 'for the B2B Marketplace Demo Shop'], ['acme-shop-e2e', 'for the Acme shop'], (string) file_get_contents($b . '/package.json')));
$env = "BACK_OFFICE_URL=http://backoffice.eu.shop.local\nSTOREFRONT_URL=http://yves.eu.shop.local\nGLUE_URL=http://glue.eu.shop.local\nMP_URL=http://mp.eu.shop.local\nGLUE_BACKEND_URL=http://glue-backend.eu.shop.local\nPROJECT_LOCATION=../..\nDEFAULT_PASSWORD=" . SECRET . "\nPRODUCT_PRICE_ABOVE_THRESHOLD=12000\n";
file_put_contents($b . '/.envs/.env.ci', $env);
file_put_contents($b . '/.envs/.env.local', $env);
$commands = $b . '/cypress/support/cy-commands/storefront/utility-commands.ts';
file_put_contents($commands, str_replace("      currency,\n", "      currency,\n      currencyDisplay: 'narrowSymbol',\n", (string) file_get_contents($commands)));
mkdir($p . '/tests/AcmeTest/Shared/Currency/_support/Helper', 0777, true);
file_put_contents($p . '/tests/AcmeTest/Shared/Currency/_support/Helper/CurrencyDataHelper.php', "<?php\n");
[$exit, $out] = run($p, ['check']);
check('the helper without its enable line is a finding', $exit === 1 && str_contains($out, 'CurrencyDataHelper: tests/AcmeTest/Shared/Currency/_support/Helper/CurrencyDataHelper.php exists but tests/PyzTest/Zed/TestifyBackendApi/codeception.dynamic.fixtures.yml is absent'));
mkdir($p . '/tests/PyzTest/Zed/TestifyBackendApi', 0777, true);
file_put_contents($p . '/tests/PyzTest/Zed/TestifyBackendApi/codeception.dynamic.fixtures.yml', "suites:\n    DynamicFixtures:\n        modules:\n            enabled:\n                - \\AcmeTest\\Shared\\Currency\\Helper\\CurrencyDataHelper\n");
[$exit, $out] = run($p, ['check']);
check('an adapted copy: no finding, exit 0', $exit === 0 && str_contains($out, 'check: tests/cypress-boilerplate — no finding'));
[$exit, $out] = run($p, ['check'], ['check-ignore' => ['exit' => 0, 'out' => ".gitignore:2:/tests\ttests/cypress-boilerplate\n"]]);
check('a git-ignored copy is a finding', $exit === 1 && str_contains($out, 'is git-ignored'));

// --- render-skill ---
$p = project('render');
run($p, ['vendor', '--from', source('render')]);
[$exit, $out] = run($p, ['render-skill', '--harness', 'copilot', '--locator', 'data-qa', '--ci-jobs', 'cypress-quality-gate,cypress-nightly']);
check('a CI job that is in no workflow: not rendered, exit 1', $exit === 1 && str_contains($out, 'no job cypress-nightly') && !is_dir($p . '/.github/skills'));
[$exit, $out] = run($p, ['render-skill', '--harness', 'copilot', '--locator', 'data-qa', '--ci-jobs', 'steps']);
check('a key nested in a job is not a job id', $exit === 1 && str_contains($out, 'no job steps'));
[$exit, $out] = run($p, ['render-skill', '--harness', 'copilot', '--locator', 'data-qa', '--ci-jobs', 'cypress-quality-gate,cypress-e2e']);
$skill = $p . '/.github/skills/cypress-tests/SKILL.md';
$text = is_file($skill) ? (string) file_get_contents($skill) : '';
check('copilot: rendered into .github/skills/cypress-tests/SKILL.md', $exit === 0 && $text !== '');
check('rendered: frontmatter, no placeholder left', str_starts_with($text, "---\nname: cypress-tests\n") && !str_contains($text, '{{'));
check('rendered: the discovered folder, areas, suffix and locator', str_contains($text, '`tests/cypress-boilerplate/`') && str_contains($text, '`backoffice`, `storefront`') && str_contains($text, '<name>.cy.ts') && str_contains($text, '`data-qa` attribute'));
check('rendered: every npm script and the CI jobs', str_contains($text, '| `npm run cy:run` | `npx cypress run` |') && str_contains($text, '`npm run code:check` | `eslint . ; prettier . --check` |') && str_contains($text, '`cypress-quality-gate`, `cypress-e2e`'));
check('rendered: lint and format as two commands', str_contains($text, "      npm run lint:check\n      npm run prettier:check\n"));
$gateSection = (string) strstr($text, '## Quality gate');
check('rendered: the quality gate never runs code:check', $gateSection !== '' && !str_contains($gateSection, 'npm run code:check'));
// The plugin's own cypress-tests skill and the skills that point to its gate name the same non-masking commands.
$pluginSkills = SCRIPT_DIR . '/../..';
$gateFiles = array_merge(glob($pluginSkills . '/cypress-tests/*.md') ?: [], glob($pluginSkills . '/cypress-tests/references/*.md') ?: [], [$pluginSkills . '/spryker-bugfix/stages.md']);
$masking = array_values(array_filter($gateFiles, static fn (string $f): bool => str_contains((string) file_get_contents($f), 'npm run code:check')));
check('plugin skills: no gate on npm run code:check (' . implode(', ', array_map('basename', $masking)) . ')', count($gateFiles) > 3 && $masking === []);
check('plugin cypress-tests skill: the gate is lint:check and prettier:check', str_contains((string) file_get_contents($pluginSkills . '/cypress-tests/SKILL.md'), '`npm run lint:check && npm run prettier:check`'));
check('rendered: env file and key names, never a value', str_contains($text, '`.envs/.env.ci`, `.envs/.env.local`') && str_contains($text, '`DEFAULT_PASSWORD`') && !str_contains($text, SECRET));
mkdir($p . '/.claude/skills', 0777, true);
[$exit, $out] = run($p, ['render-skill', '--harness', 'claude', '--locator', 'data-qa', '--ci-jobs', 'cypress-quality-gate,cypress-e2e']);
check('an existing skills folder of the harness is used', $exit === 0 && is_file($p . '/.claude/skills/cypress-tests/SKILL.md'));
file_put_contents($skill, "---\nname: cypress-tests\n---\n# edited by the team\n");
[$exit, $out] = run($p, ['render-skill', '--harness', 'copilot', '--locator', 'data-qa', '--ci-jobs', 'cypress-e2e']);
check('an edited skill is kept; the rendered one goes to .ai-dev', $exit === 1 && str_contains((string) file_get_contents($skill), 'edited by the team') && is_file($p . '/.ai-dev/cypress-migration/cypress-tests.SKILL.md'));
$p = project('render-other-folder');
run($p, ['vendor', '--from', source('render-other-folder')]);
mkdir($p . '/.github/skills', 0777, true);
[$exit, $out] = run($p, ['render-skill', '--harness', 'claude', '--locator', 'data-qa', '--ci-jobs', 'cypress-e2e']);
check('the only existing skills folder is used, whatever the harness', $exit === 0 && is_file($p . '/.github/skills/cypress-tests/SKILL.md') && !is_dir($p . '/.claude'));
$p = project('render-vscode');
run($p, ['vendor', '--from', source('render-vscode')]);
[$exit, $out] = run($p, ['render-skill', '--harness', 'vscode', '--locator', 'data-qa', '--ci-jobs', 'cypress-e2e']);
check('--harness vscode renders the copilot form into .github/skills', $exit === 0 && is_file($p . '/.github/skills/cypress-tests/SKILL.md') && !is_dir($p . '/.claude'));
[$exit, $out] = run($p, ['render-skill', '--harness', 'claude', '--locator', 'data-qa']);
check('a project with a workflow file: --ci-jobs is required, exit 2', $exit === 2 && str_contains($out, '--ci-jobs'));
$p = project('render-no-ci');
run($p, ['vendor', '--from', source('render-no-ci')]);
exec('rm -rf ' . escapeshellarg($p . '/.github/workflows'));
[$exit, $out] = run($p, ['render-skill', '--harness', 'claude', '--locator', 'data-qa']);
$text = (string) @file_get_contents($p . '/.claude/skills/cypress-tests/SKILL.md');
check('no workflow file: --ci-jobs is optional, the CI section names no job', $exit === 0 && str_contains($text, '## CI') && !str_contains($text, '{{') && !str_contains($text, 'The jobs '));
@unlink($p . '/.claude/skills/cypress-tests/SKILL.md');
[$exit, $out] = run($p, ['render-skill', '--harness', 'claude', '--locator', 'data-qa', '--ci-jobs', 'e2e-pipeline']);
check('no workflow file: the given --ci-jobs of another CI system are rendered as given', $exit === 0 && str_contains((string) @file_get_contents($p . '/.claude/skills/cypress-tests/SKILL.md'), '`e2e-pipeline`'));

// --- writes stay inside the project ---
$outside = array_values(array_diff(scandir($tmp . '/vendor') ?: [], ['.', '..']));
check('nothing is written next to the project but the test files', $outside === ['clone', 'git-probes.json', 'project']);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

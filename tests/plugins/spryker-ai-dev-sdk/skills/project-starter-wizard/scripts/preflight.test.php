<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts';

/** Zero-dependency tests for preflight.php: a fixture project, every host probe replaced by a JSON file. No Docker, no network. Run: php tests/plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts/preflight.test.php */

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

const FIXTURE_PROJECT = __DIR__ . '/fixtures/preflight/project';
const SECRET = 'ghp_FIXTURE_TOKEN_VALUE';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

/** A fresh copy of the fixture project. */
function project(string $name): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    copy_tree(FIXTURE_PROJECT, $dir);

    return $dir;
}

/**
 * @param array<string, mixed> $probes
 * @return array{0: int, 1: string} exit code, combined output
 */
function preflight(string $project, array $probes, array $args = [], array $extraEnv = []): array
{
    file_put_contents($project . '/../probes-' . basename($project) . '.json', json_encode($probes));
    $env = ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_TEST' => '1', 'SPRYKER_PREFLIGHT_PROBES' => $project . '/../probes-' . basename($project) . '.json'] + $extraEnv;
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/preflight.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/** The output lines under one bucket heading. */
function bucket(string $output, string $heading): string
{
    $lines = explode("\n", $output);
    $in = false;
    $found = [];
    foreach ($lines as $line) {
        if ($line !== '' && $line[0] !== ' ') {
            $in = str_starts_with($line, $heading);
            continue;
        }
        if ($in) {
            $found[] = $line;
        }
    }

    return implode("\n", $found);
}

/** A machine with nothing to do: Docker up, this clone booted, the SDK at its pin, every host name present. */
function good_probes(string $root): array
{
    return [
        'commands' => [
            'docker-version' => ['out' => "Docker version 27.1.1, build 63125853e3\n"],
            'docker-ps' => ['out' => "shop_dev_yves_eu_1|running|shop_dev|{$root}/docker/deployment/default|0.0.0.0:80->80/tcp\nother_dev_db_1|running|other_dev|/elsewhere/docker/deployment/default|3306/tcp\n"],
            'docker-volumes' => ['out' => "shop_dev_data_sync\nshop_dev_search\nother_dev_db\n"],
            'github-rate' => ['out' => '{"resources":{"core":{"limit":60,"remaining":51,"reset":1700000000}}}'],
            'df' => ['out' => "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/disk1 970000000 400000000 104857600 80% /\n"],
            'git-remote' => ['out' => "origin\tgit@github.com:spryker-shop/b2b-demo-marketplace.git (fetch)\norigin\tgit@github.com:spryker-shop/b2b-demo-marketplace.git (push)\n"],
            'sdk-head' => ['out' => "0123456789abcdef0123456789abcdef01234567\n"],
            'sdk-tags' => ['out' => "1.76.0\n"],
            'git-status' => ['out' => " M composer.json\n M composer.lock\n M src/Pyz/Zed/Console/ConsoleDependencyProvider.php\n?? .ai-dev/run.log\n?? .github/skills/a/SKILL.md\n"],
            'git-show-config' => ['out' => (string) file_get_contents(FIXTURE_PROJECT . '/config/Shared/config_default.php')],
            'git-log' => ['out' => "abc1234 2026-11-01 Initial demoshop\n"],
            'git-count' => ['out' => "1\n"],
        ],
        'files' => [
            '/etc/hosts' => "127.0.0.1 localhost\n127.0.0.1 yves.eu.shop.local backoffice.eu.shop.local # demo\n127.0.0.1 queue.shop.local mail.shop.local\n",
            'composer-auth' => '{"github-oauth":{"github.com":"' . SECRET . '"}}',
        ],
        'env' => ['HOME' => '/home/dev'],
        'platform' => ['os' => 'Darwin', 'wsl' => false],
    ];
}

$tmp = sys_get_temp_dir() . '/preflight_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

// --- read-only by construction: every probe the script runs is a reading command ---
$source = (string) file_get_contents(SCRIPT_DIR . '/preflight.php');
preg_match_all("/pc_probe\\('([a-z-]+)', \\[([^\\]]+)\\]/", $source, $calls, PREG_SET_ORDER);
$readOnly = ['docker -v', "docker ps", "docker volume ls", 'curl -s', 'df -Pk', 'git remote -v', 'git status', 'git show HEAD:', 'git log', 'git rev-list', 'git -C docker rev-parse', 'git -C docker tag --points-at'];
$writers = [];
foreach ($calls as $call) {
    $command = str_replace(["'", ', '], ['', ' '], $call[2]);
    $ok = false;
    foreach ($readOnly as $prefix) {
        $ok = $ok || str_starts_with($command, $prefix);
    }
    if (!$ok) {
        $writers[] = $command;
    }
}
check('every probe is a reading command (no rm, sudo, clone, prune, stop, checkout)', count($calls) >= 12 && $writers === []);

// --- the probe seam counts only with AIDEV_HOOK_TEST=1 (pc_fixture() in a child process; no probe runs) ---
file_put_contents($tmp . '/seam-probes.json', json_encode(['env' => ['HOME' => '/seam']]));
$seam = static function (array $env) use ($tmp): string {
    $process = proc_open([PHP_BINARY, '-r', 'require $argv[1]; echo json_encode(pc_fixture());', SCRIPT_DIR . '/preflight.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, ['PATH' => (string) getenv('PATH'), 'SPRYKER_PREFLIGHT_PROBES' => $tmp . '/seam-probes.json'] + $env);
    $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $output;
};
check('SPRYKER_PREFLIGHT_PROBES without AIDEV_HOOK_TEST=1: ignored', $seam([]) === 'null');
check('SPRYKER_PREFLIGHT_PROBES with AIDEV_HOOK_TEST=1: used', $seam(['AIDEV_HOOK_TEST' => '1']) === '{"env":{"HOME":"\/seam"}}');

// --- a machine with nothing to do ---
$p = project('good');
mkdir($p . '/docker');
touch($p . '/docker/sdk');
mkdir($p . '/.ai-dev');
file_put_contents($p . '/.ai-dev/gate-baseline.json', json_encode(['baselineSafe' => true, 'errors' => [], 'gatingCount' => 3, 'warningCount' => 2]));
[$code, $out] = preflight($p, good_probes($p));
check('nothing to do: exit 0, 0 stop / fix-myself / developer', $code === 0 && str_starts_with($out, 'preflight: 0 stop, 0 fix-myself, 0 for the developer — detail .ai-dev/preflight-report.md'));
check('flavor: b2b-marketplace from the composer.json name', str_contains($out, 'flavor: b2b-marketplace (composer.json name spryker-shop/b2b-demo-marketplace)'));
check('booted: the container is attributed by its compose working directory', str_contains($out, 'booted: 1 running container(s) of this clone') && str_contains($out, 'clean-data and a re-boot'));
check('volumes of this clone are its own, not a collision', str_contains($out, 'volumes: 2 for namespace shop_dev, with containers of this clone — its own'));
check('ports: the clone\'s own container on :80 is not a foreign holder', str_contains($out, 'ports: no other project publishes 80/443'));
check('composer: the token is reported present, its value never', str_contains($out, 'a GitHub token is set') && !str_contains($out, SECRET) && !str_contains((string) file_get_contents($p . '/.ai-dev/preflight-report.md'), SECRET));
$report = (string) file_get_contents($p . '/.ai-dev/preflight-report.md');
check('INFO on stdout is capped; the rest is named', str_contains(bucket($out, 'INFO'), 'more in .ai-dev/preflight-report.md'));
check('sdk at the pin (a tag)', str_contains($report, 'docker sdk: docker/ is at the pin 1.76.0'));
check('hosts: application and web service names found, tcp endpoints ignored', str_contains($report, 'hosts: all 4 host names of deploy.dev.yml are in /etc/hosts'));
check('remote: origin on the demoshop upstream is recorded for the close', str_contains($report, 'origin is the demoshop upstream'));
check('inventory: regions over every deploy file, stores, manifests, CI jobs', str_contains((string) file_get_contents($p . '/.ai-dev/preflight-report.md'), 'regions: EU (2 deploy files), US (1 deploy file)') && str_contains((string) file_get_contents($p . '/.ai-dev/preflight-report.md'), 'stores: AT, DE; manifests: full_EU.yml; config/install: EU') && str_contains((string) file_get_contents($p . '/.ai-dev/preflight-report.md'), 'ci.yml: validation, functional'));
check('evidence: the SDK delta and tooling are not counted as changes', str_contains($out, 'beyond the SDK delta: none') && str_contains($out, 'untracked data, CSV or patch files: none'));
check('evidence: namespaces as committed, the decision left to the model', str_contains($out, 'PROJECT_NAMESPACES: Pyz — as committed in HEAD') && str_contains($out, 'the decision is yours'));
check('baseline: a sound baseline is reported with its counts', str_contains((string) file_get_contents($p . '/.ai-dev/preflight-report.md'), 'gate baseline: sound (3 gating, 2 warning findings recorded)'));
check('not checked: real business data needs a database query', str_contains(bucket($out, 'NOT CHECKED'), 'real business data'));
check('the report file holds every bucket', str_contains((string) file_get_contents($p . '/.ai-dev/preflight-report.md'), '## INFO'));
check('.ai-dev/.gitignore `*` is written; the project .gitignore is not', (string) @file_get_contents($p . '/.ai-dev/.gitignore') === "*\n" && !is_file($p . '/.gitignore'));
file_put_contents($p . '/.ai-dev/.gitignore', "*\n!keep\n");
preflight($p, good_probes($p));
check('an existing .ai-dev/.gitignore is kept', file_get_contents($p . '/.ai-dev/.gitignore') === "*\n!keep\n");

// --- a machine with work for the developer and for the model ---
$q = project('work');
$probes = good_probes($q);
$probes['commands']['docker-ps'] = ['exit' => 1, 'out' => "Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?\n"];
$probes['commands']['github-rate'] = ['out' => '{"resources":{"core":{"limit":60,"remaining":0,"reset":1700000000}}}'];
$probes['commands']['df'] = ['out' => "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/disk1 970000000 960000000 5242880 99% /\n"];
$probes['files']['/etc/hosts'] = "127.0.0.1 localhost yves.eu.shop.local\n# 127.0.0.1 backoffice.eu.shop.local\n";
unset($probes['files']['composer-auth']);
$probes['platform'] = ['os' => 'Windows', 'wsl' => false];
[$code, $out] = preflight($q, $probes);
$developer = bucket($out, 'DEVELOPER');
$fix = bucket($out, 'FIX MYSELF');
check('findings: exit 1', $code === 1);
check('daemon down: an up-front ask, not a stop', str_contains($developer, 'the Docker daemon does not answer') && !str_contains(bucket($out, 'STOP'), 'docker'));
check('hosts: only the missing names, one exact command (a commented line does not count)', str_contains($developer, 'echo "127.0.0.1 backoffice.eu.shop.local mail.shop.local queue.shop.local" | sudo tee -a /etc/hosts'));
check('composer: no token and an exhausted rate limit, each with the command for the developer', str_contains($developer, 'no GitHub token for Composer') && str_contains($developer, 'exhausted (0 of 60') && str_contains($developer, 'composer config --global github-oauth.github.com <token>'));
check('disk: nearly full', str_contains($developer, 'disk: 5 GB free on /'));
check('platform: native Windows — the developer runs the boot', str_contains($developer, 'platform: Windows'));
check('sdk missing: fix-myself, the three single commands at the pin', str_contains($fix, 'docker/sdk is missing; pin 1.76.0') && str_contains($fix, 'git clone https://github.com/spryker/docker-sdk.git docker') && str_contains($fix, 'git -C docker fetch --depth 1 origin 1.76.0') && str_contains($fix, 'git -C docker checkout 1.76.0'));
check('baseline missing on a new run: fix-myself, capture after the unmodified decision', str_contains($fix, 'gate baseline: missing') && str_contains($fix, 'preflight.php baseline'));
check('the report names the developer commands in bash blocks', str_contains((string) file_get_contents($q . '/.ai-dev/preflight-report.md'), "```bash\n  echo \"127.0.0.1 backoffice.eu.shop.local"));

// --- a volume collision and a foreign holder of port 80 ---
$v = project('collision');
$probes = good_probes($v);
$probes['commands']['docker-ps'] = ['out' => "old_dev_frontend_1|running|old_dev|/somewhere/else/docker/deployment/default|0.0.0.0:80->80/tcp, 0.0.0.0:443->443/tcp\n"];
[$code, $out] = preflight($v, $probes, ['--only', 'docker']);
$developer = bucket($out, 'DEVELOPER');
check('collision: volumes of the namespace without a container of this clone are a BLOCKER with the ranked fixes', $code === 1 && str_contains($developer, 'volumes: BLOCKER — 2 volume(s) shop_dev_*') && str_contains($developer, '(2) override only the deploy `namespace:`') && str_contains($developer, 'docker volume rm shop_dev_data_sync shop_dev_search'));
check('ports: a foreign container on 80/443, the stop command for the developer', str_contains($developer, 'another project holds 80/443: old_dev_frontend_1') && str_contains($developer, 'docker stop old_dev_frontend_1'));
check('--only docker: no other check runs', !str_contains($out, 'flavor:') && !str_contains($out, 'hosts:'));
[$code, $out] = preflight($v, $probes, ['--only', 'docker', '--namespace', 'acme_dev']);
check('--namespace: the interview\'s namespace is checked instead', str_contains($out, 'volumes: none for namespace acme_dev'));

// --- checks that cannot run ---
$n = project('offline');
[$code, $out] = preflight($n, ['commands' => [], 'files' => [], 'env' => [], 'platform' => ['os' => 'Linux', 'wsl' => true]], ['--only', 'docker,composer,disk,platform,remote,evidence']);
$notChecked = bucket($out, 'NOT CHECKED');
check('no Docker CLI: an up-front ask to install it, for the developer only', str_contains(bucket($out, 'DEVELOPER'), 'the Docker CLI is not installed') && !str_contains(bucket($out, 'FIX MYSELF') . $notChecked, 'Docker CLI'));
check('no network, no df, no git: "not checked" with the reason, not a script failure', str_contains($notChecked, 'github rate limit: curl exit 127') && str_contains($notChecked, 'disk: df -Pk / gave no free space') && str_contains($notChecked, 'git remote:') && str_contains($notChecked, 'evidence: git status failed'));
check('WSL2: the Windows hosts file is named', str_contains($out, 'platform: WSL2'));
[$code, $out] = preflight($n, ['commands' => [], 'files' => ['/.dockerenv' => ''], 'env' => [], 'platform' => ['os' => 'Linux', 'wsl' => false]], ['--only', 'docker']);
check('no Docker CLI inside the Docker PHP fallback container: not checked, no ask to install Docker', $code === 0 && str_contains(bucket($out, 'NOT CHECKED'), 'runs inside a container') && !str_contains($out, 'not installed'));

// --- the evidence of a customized clone ---
$c = project('customized');
file_put_contents($c . '/config/Shared/config_default.php', str_replace("'Pyz',", "'Acme',\n    'Pyz',", (string) file_get_contents($c . '/config/Shared/config_default.php')));
mkdir($c . '/src/Acme');
$probes = good_probes($c);
$probes['commands']['git-status'] = ['out' => " M composer.json\n M src/Pyz/Zed/Console/ConsoleDependencyProvider.php\n M config/Shared/config_default.php\n M data/import/common/EU/store.csv\n?? data/import/acme/products.csv\n?? fixes.patch\n?? .claude/settings.json\n"];
[$code, $out] = preflight($c, $probes, ['--only', 'evidence,flavor']);
$evidence = bucket($out, 'EVIDENCE');
check('evidence: tracked changes beyond the SDK delta are listed', str_contains($evidence, 'beyond the SDK delta: 2, e.g. config/Shared/config_default.php, data/import/common/EU/store.csv'));
check('evidence: untracked data and patch files, tooling ignored', str_contains($evidence, 'untracked data, CSV or patch files: 2, e.g. data/import/acme/products.csv, fixes.patch'));
check('evidence: a namespace that HEAD does not ship', str_contains($evidence, 'PROJECT_NAMESPACES: Acme, Pyz — HEAD has Pyz') && str_contains($evidence, 'src/ namespaces: Acme, Pyz'));
check('evidence is not a verdict: the exit code counts no evidence line', $code === 0);

// --- flavor and state ---
$b = project('b2c');
file_put_contents($b . '/composer.json', '{"name": "spryker-shop/b2c-demo-shop"}');
[$code, $out] = preflight($b, good_probes($b), ['--only', 'flavor']);
check('a b2c clone: stop', $code === 1 && str_contains(bucket($out, 'STOP'), 'spryker-shop/b2c-demo-shop is not a b2b or b2b-marketplace demoshop'));
$r = project('resume');
mkdir($r . '/.ai-dev');
file_put_contents($r . '/.ai-dev/project-setup.md', "---\nrun_mode: autonomous\nanswers_confirmed_at: 2026-09-21T14:11:05Z\n---\n");
[$code, $out] = preflight($r, good_probes($r), ['--only', 'state,baseline']);
check('a state file: resume, not a stop', str_contains($out, 'state: .ai-dev/project-setup.md exists — an earlier run: resume it (answers_confirmed_at set)'));
check('a state file and no baseline: do not capture one now', $code === 0 && str_contains($out, 'do not capture one now'));

// --- baseline mode ---
[$code, $out] = preflight($r, good_probes($r), ['baseline']);
check('baseline with a state file: refused, exit 1', $code === 1 && str_contains($out, 'not captured — a state file exists'));
$s = project('baseline');
mkdir($s . '/.ai-dev');
file_put_contents($s . '/.ai-dev/gate-baseline.json', json_encode(['baselineSafe' => true, 'errors' => [], 'gatingCount' => 0, 'warningCount' => 0]));
[$code, $out] = preflight($s, good_probes($s), ['baseline']);
check('an existing poisoned baseline (0 findings): unsound, not overwritten', $code === 1 && str_contains($out, 'exists and is unsound (0 findings in every group') && str_contains((string) file_get_contents($s . '/.ai-dev/gate-baseline.json'), '"gatingCount":0'));
$u = project('capture');
[$code, $out] = preflight($u, good_probes($u), ['baseline']);
check('capture: validate.php gate --save runs, the saved file is checked', str_contains($out, 'gate --save .ai-dev/gate-baseline.json') && ($code === 0 || str_contains($out, 'gate baseline: ')));
check('capture on a gate-clean fixture: never reported sound', $code === 1);

// --- the report date is local time, as run-log.php writes it (TZ, else the system zone, else php.ini) ---
$t = project('zone');
preflight($t, good_probes($t), ['--only', 'flavor'], ['TZ' => 'Pacific/Kiritimati']);
preg_match('/^Date: (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)$/m', (string) @file_get_contents($t . '/.ai-dev/preflight-report.md'), $m);
check('report date in the TZ zone', isset($m[1]) && abs((new DateTimeImmutable($m[1], new DateTimeZone('Pacific/Kiritimati')))->getTimestamp() - time()) < 300);

// --- the origin URL loses its user info before output and report ---
$o = project('remote-credentials');
$probes = good_probes($o);
$probes['commands']['git-remote'] = ['out' => "origin\thttps://deploy:" . SECRET . "@git.example.com/acme/shop.git (fetch)\norigin\thttps://deploy:" . SECRET . "@git.example.com/acme/shop.git (push)\n"];
[$code, $out] = preflight($o, $probes, ['--only', 'remote']);
$remoteReport = (string) @file_get_contents($o . '/.ai-dev/preflight-report.md');
check('remote: the credentials of the origin URL are not printed or written to the report', str_contains($out, 'git remote: origin https://git.example.com/acme/shop.git') && !str_contains($out . $remoteReport, SECRET) && !str_contains($out . $remoteReport, 'deploy:') && str_contains($remoteReport, 'https://git.example.com/acme/shop.git'));

// --- values from .git.docker and the deploy file reach a printed command only as plain names ---
$e = project('unsafe-values');
file_put_contents($e . '/.git.docker', "1.76.0; touch pwned\n");
file_put_contents($e . '/deploy.dev.yml', str_replace('yves.eu.shop.local:', 'yves.eu.shop.local$(touch pwned):', (string) file_get_contents($e . '/deploy.dev.yml')));
$probes = good_probes($e);
$probes['files']['/etc/hosts'] = "127.0.0.1 localhost\n";
[$code, $out] = preflight($e, $probes, ['--only', 'sdk,hosts']);
$developer = bucket($out, 'DEVELOPER');
check('sdk: a pin with other characters is a finding without a command', $code === 1 && str_contains($developer, 'docker sdk: the .git.docker pin is not a tag or commit name') && !str_contains($out, 'git clone') && !str_contains($out, 'checkout'));
check('hosts: a host name with other characters is a finding; the command holds only the plain names', str_contains($developer, '1 host name(s) of deploy.dev.yml are not plain host names') && str_contains($developer, 'echo "127.0.0.1 backoffice.eu.shop.local mail.shop.local queue.shop.local" | sudo tee') && !str_contains($out, 'pwned'));

// --- a line break inside a UTF-8 character (byte 0x85) is not a line break ---
$h = project('utf8-hosts');
$probes = good_probes($h);
$probes['files']['/etc/hosts'] = "127.0.0.1 localhost yves.eu.shop.local backoffice.eu.shop.local queue.shop.local\n# Å 127.0.0.1 mail.shop.local\n";
[$code, $out] = preflight($h, $probes, ['--only', 'hosts']);
check('hosts: a comment with "Å" stays one comment line', $code === 1 && str_contains(bucket($out, 'DEVELOPER'), 'echo "127.0.0.1 mail.shop.local" | sudo tee'));

// --- inside the Docker PHP fallback the hosts file is the container's: not checked, never missing ---
$k = project('container-hosts');
$probes = good_probes($k);
$probes['files']['/etc/hosts'] = "127.0.0.1 localhost\n";
$probes['files']['/.dockerenv'] = '';
[$code, $out] = preflight($k, $probes, ['--only', 'hosts']);
check('hosts inside a container: not checked with the reason, no command', $code === 0 && str_contains(bucket($out, 'NOT CHECKED'), 'hosts: the script runs inside a container') && !str_contains($out, 'sudo tee'));

// --- a host file that passes is_file() and is_readable() but fails to read: null, not an empty file ---
$failingRead = 'stream_wrapper_register("fail", get_class(new class {
    public $context;
    public function url_stat(string $path, int $flags): array { return ["mode" => 0100444, "size" => 10]; }
    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool { return false; }
}));
require $argv[1];
echo json_encode(pc_host_file("/etc/hosts", "fail://hosts"));';
$process = proc_open([PHP_BINARY, '-r', $failingRead, SCRIPT_DIR . '/preflight.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, ['PATH' => (string) getenv('PATH')]);
$readResult = (string) stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);
check('a host file whose read fails: null ("cannot be read"), not an empty file', $readResult === 'null');

// --- --only baseline: the check of the saved file, without reading it into the conversation ---
$g = project('preflight-baseline');
mkdir($g . '/.ai-dev');
file_put_contents($g . '/.ai-dev/project-setup.md', "---\nrun_mode: autonomous\n---\n");
file_put_contents($g . '/.ai-dev/preflight-baseline.json', json_encode(['check' => 'preflight', 'problemCount' => 4, 'warningCount' => 1, 'urlDuplicates' => [], 'errors' => []]));
[$code, $out] = preflight($g, good_probes($g), ['--only', 'baseline']);
check('--only baseline: a sound preflight-baseline.json is accepted', $code === 0 && str_contains($out, 'gate baseline: sound — .ai-dev/preflight-baseline.json (5 preflight findings recorded'));
file_put_contents($g . '/.ai-dev/preflight-baseline.json', json_encode(['check' => 'preflight', 'problemCount' => 0, 'warningCount' => 0, 'errors' => []]));
[$code, $out] = preflight($g, good_probes($g), ['--only', 'baseline']);
check('--only baseline: an all-empty preflight-baseline.json is unsound, named', $code === 0 && str_contains($out, 'gate baseline: .ai-dev/preflight-baseline.json: 0 findings in every group') && str_contains($out, 'do not capture one now'));

// --- the detail lists of the report are capped; --full-detail writes every line ---
$l = project('long-detail');
$probes = good_probes($l);
$probes['commands']['git-status'] = ['out' => implode('', array_map(static fn (int $i): string => sprintf(" M src/Pyz/Zed/F%02d.php\n", $i), range(1, 30)))];
preflight($l, $probes, ['--only', 'evidence']);
$report = (string) @file_get_contents($l . '/.ai-dev/preflight-report.md');
check('report: a detail list stops at 20 lines and says how to get the rest', str_contains($report, 'src/Pyz/Zed/F20.php') && !str_contains($report, 'src/Pyz/Zed/F21.php') && str_contains($report, '… 10 more lines: run again with --full-detail'));
[$code, $out] = preflight($l, $probes, ['--only', 'evidence', '--full-detail']);
$report = (string) @file_get_contents($l . '/.ai-dev/preflight-report.md');
check('--full-detail: every detail line in the report', $code === 0 && str_contains($report, 'src/Pyz/Zed/F30.php') && !str_contains($report, 'more lines'));

// --- usage ---
[$code] = preflight($tmp, good_probes($tmp));
check('no composer.json: exit 2', $code === 2);
[$code, $out] = preflight($p, good_probes($p), ['--only', 'nonsense']);
check('an unknown check: exit 2', $code === 2 && str_contains($out, 'Unknown check nonsense'));
[$code, $out] = preflight($p, good_probes($p), ['--help']);
check('--help: exit 0, the buckets, the read-only rule, the exit codes', $code === 0 && str_contains($out, 'DEVELOPER') && str_contains($out, 'Reads only') && str_contains($out, 'Exit codes'));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

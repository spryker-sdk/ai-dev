<?php

declare(strict_types=1);

/**
 * Tests for profiler-read.php: a temporary project with a stub Profile class in vendor/autoload.php and
 * stored profiles under data/tmp/profiler. No Docker, no network.
 * Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-profiler/scripts/profiler-read.test.php
 */

const SCRIPT = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-profiler/scripts/profiler-read.php';

$failures = 0;
function check(string $name, bool $ok, string $output = ''): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
        echo $output === '' ? '' : '         ' . str_replace("\n", "\n         ", trim($output)) . "\n";
    }
}

/**
 * @param list<string> $command
 *
 * @return array{0: int, 1: string} exit code, combined output
 */
function run_command(array $command, ?string $cwd = null): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

// The script runs in the project container, which can have PHP 7.4. The checker needs the vendor/ of
// this repository; the CI job without it runs the checker in the Validation job instead.
if (!is_file(__DIR__ . '/../../../../../../vendor/autoload.php')) {
    echo "  skip profiler-read.php runs on PHP 7.4: no vendor/autoload.php for bin/php74-check.php\n";
} else {
    [$code, $out] = run_command([PHP_BINARY, __DIR__ . '/../../../../../../bin/php74-check.php', SCRIPT]);
    check('profiler-read.php runs on PHP 7.4 (bin/php74-check.php)', $code === 0, $out);
}

$project = sys_get_temp_dir() . '/profiler-read-test-' . bin2hex(random_bytes(4));
$profilerDir = $project . '/data/tmp/profiler';
mkdir($profilerDir, 0777, true);
mkdir($project . '/vendor', 0777, true);
file_put_contents($project . '/vendor/autoload.php', <<<'PHP'
<?php

namespace Symfony\Component\HttpKernel\Profiler {
    class Profile
    {
        private $collectors = [];

        public function __construct(string $token)
        {
        }

        public function setCollectors(array $collectors): void
        {
            $this->collectors = $collectors;
        }

        public function setChildren(array $children): void
        {
        }

        public function hasCollector(string $name): bool
        {
            return isset($this->collectors[$name]);
        }

        public function getCollector(string $name)
        {
            return $this->collectors[$name];
        }
    }
}

namespace {
    class ProfilerReadTestPropelCollector
    {
        public $count;

        public function getTotalQueryCount(): int
        {
            return $this->count;
        }

        public function getTotalUniqueQueryCount(): int
        {
            return $this->count;
        }
    }
}
PHP);
require $project . '/vendor/autoload.php';

// index.csv lists the oldest profile first; the script reads the newest first.
$queries = ['aaaa01' => 5, 'aaaa02' => 9, 'aaaa03' => 5, 'aaaa04' => 7, 'aaaa05' => 5];
$index = '';
$time = time() - 30;
foreach ($queries as $token => $count) {
    $collector = new ProfilerReadTestPropelCollector();
    $collector->count = $count;
    $file = sprintf('%s/%s/%s/%s', $profilerDir, substr($token, -2, 2), substr($token, -4, 2), $token);
    mkdir(dirname($file), 0777, true);
    file_put_contents($file, serialize(['data' => ['propel' => $collector]]));
    $index .= sprintf("%s,127.0.0.1,GET,/en/page-%s,%d,,200\n", $token, $token, $time++);
}
file_put_contents($profilerDir . '/index.csv', $index);

[$code, $out] = run_command([PHP_BINARY, SCRIPT, '--list'], $project);
$list = json_decode($out, true);
check('--list reads index.csv, the newest profile first', $code === 0 && is_array($list) && $list['count'] === 5
    && array_column($list['profiles'], 'token') === ['aaaa05', 'aaaa04', 'aaaa03', 'aaaa02', 'aaaa01'] && preg_match('/^2\ds ago$/', $list['newest_profile']) === 1, $out);

[$code, $out] = run_command([PHP_BINARY, SCRIPT, '--worst=queries'], $project);
$worst = json_decode($out, true);
check('--worst: the highest count first; profiles with the same count keep the index order', $code === 0 && is_array($worst)
    && array_column($worst['worst'], 'token') === ['aaaa02', 'aaaa04', 'aaaa05', 'aaaa03', 'aaaa01'], $out);

[$code, $out] = run_command([PHP_BINARY, SCRIPT, '--worst=nope'], $project);
check('an unknown metric: exit 1, the error as JSON on stdout', $code === 1 && str_contains($out, '"error": "Unknown metric \"nope\"'), $out);

exec('rm -rf ' . escapeshellarg($project));
exit($failures === 0 ? 0 : 1);

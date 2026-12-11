<?php

declare(strict_types=1);

/** The script under test: the test lives in tests/plugins/, the script in the plugin. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/harvest-source-materials/scripts';

/**
 * Zero-dependency tests for derive-images.php: a scratch project and a scratch harvest folder with images
 * drawn by the gd extension. No network, no Docker, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/harvest-source-materials/scripts/derive-images.test.php
 */

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return array{0: int, 1: string} */
function run(string $cwd, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/derive-images.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/** A portrait with a red band in the top 100 px (the "head") and blue below; a green landscape; a small square. */
function draw_harvest(string $dir): void
{
    @mkdir("{$dir}/images/J1/navy", 0777, true);
    @mkdir("{$dir}/editorial", 0777, true);
    $portrait = imagecreatetruecolor(600, 900);
    imagefill($portrait, 0, 0, imagecolorallocate($portrait, 0, 0, 255));
    imagefilledrectangle($portrait, 0, 0, 599, 99, imagecolorallocate($portrait, 255, 0, 0));
    imagejpeg($portrait, "{$dir}/images/J1/navy/main-1.jpg", 90);
    $landscape = imagecreatetruecolor(1600, 1000);
    imagefill($landscape, 0, 0, imagecolorallocate($landscape, 0, 200, 0));
    imagepng($landscape, "{$dir}/images/J1/navy/action-1.png");
    $small = imagecreatetruecolor(120, 120);
    imagefill($small, 0, 0, imagecolorallocate($small, 50, 50, 50));
    imagegif($small, "{$dir}/editorial/icon.gif");
    file_put_contents("{$dir}/images/notes.txt", 'not an image');
}

function pixel(string $file, int $x, int $y): array
{
    $image = str_ends_with($file, '.png') ? imagecreatefrompng($file) : imagecreatefromjpeg($file);
    $c = imagecolorat($image, $x, $y);

    return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
}

/** @return array<string, string> */
function snapshot(string $dir): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[substr($file->getPathname(), strlen($dir) + 1)] = md5_file($file->getPathname());
    }
    ksort($files);

    return $files;
}

if (!extension_loaded('gd')) {
    echo "the gd extension is needed\n";
    exit(1);
}

$tmp = sys_get_temp_dir() . '/derive_images_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);
$project = "{$tmp}/clone";
$harvest = "{$tmp}/acme-harvest/out";
@mkdir($project, 0777, true);
file_put_contents("{$project}/composer.json", '{}');
draw_harvest($harvest);
$originals = snapshot($harvest);
$dest = 'frontend/static/images/products';

echo "help and usage\n";
[$code, $out] = run($tmp, ['--help']);
check('--help exits 0 and names the top offset', $code === 0 && str_contains($out, '--top-offset'));
[$code] = run($tmp, []);
check('no argument exits 2', $code === 2);
[$code, $out] = run($tmp, ['--from', $harvest, '--to', $dest, '--size', 'small=300x300:crop', '--budget', '1M']);
check('no composer.json exits 2', $code === 2 && str_contains($out, 'composer.json'));

echo "derivatives of product images\n";
[$code, $out] = run($project, ['--from', "{$harvest}/images", '--to', $dest, '--size', 'small=300x300:crop', '--size', 'large=1200x1200:fit', '--budget', '2M']);
check('exit 0', $code === 0);
$small = "{$project}/{$dest}/J1/navy/main-1-small.jpg";
$large = "{$project}/{$dest}/J1/navy/main-1-large.jpg";
check('the path below --from is kept, the size name appended', is_file($small) && is_file($large) && is_file("{$project}/{$dest}/J1/navy/action-1-small.png"));
check('small crop: exactly 300x300', getimagesize($small)[0] === 300 && getimagesize($small)[1] === 300);
check('portrait crop from the top: the red band (the head) is at the top', pixel($small, 150, 3)[0] > 200 && pixel($small, 150, 3)[2] < 60);
check('portrait crop from the top: the bottom is the blue body', pixel($small, 150, 296)[2] > 200);
check('large fit of a smaller source: its own size, not upscaled', getimagesize($large)[0] === 600 && getimagesize($large)[1] === 900);
check('landscape fit: 1200x750, aspect kept', getimagesize("{$project}/{$dest}/J1/navy/action-1-large.png")[0] === 1200 && getimagesize("{$project}/{$dest}/J1/navy/action-1-large.png")[1] === 750);
check('small and large differ in byte size', filesize($small) < filesize($large));
check('the originals are unchanged', snapshot($harvest) === $originals);
check('a non-image file is ignored', !is_file("{$project}/{$dest}/notes-small.txt"));
check('output: written count, total against the budget, cropped files to look at', str_contains($out, '4 file(s) written') && str_contains($out, 'of budget 2.0 MB') && str_contains($out, 'look at each one'));
$detail = (string) @file_get_contents("{$project}/.ai-dev/harvest-source-materials/derive-images.md");
check('detail: the crop offset in source pixels (3% of 900 = 27)', str_contains($detail, 'main-1-small.jpg — 300x300') && str_contains($detail, 'y 27 (source px)'));
check('detail: the own-size note for the smaller source', str_contains($detail, 'own size'));
check('detail: a look-at line for each cropped file', substr_count($detail, 'look at: ') === 2);

echo "existing files, force, offset\n";
$before = md5_file($small);
[$code, $out] = run($project, ['--from', "{$harvest}/images", '--to', $dest, '--size', 'small=300x300:crop', '--size', 'large=1200x1200:fit', '--budget', '2M']);
check('a second run keeps the existing files', $code === 0 && str_contains($out, '0 file(s) written, 4 kept') && md5_file($small) === $before);
[$code] = run($project, ['--from', "{$harvest}/images/J1/navy/main-1.jpg", '--to', $dest, '--size', 'small=300x300:crop', '--budget', '2M', '--force', '--top-offset', '0']);
check('--force with --top-offset 0 rewrites the file from a single source file', $code === 0 && is_file("{$project}/{$dest}/main-1-small.jpg"));

echo "findings\n";
[$code, $out] = run($project, ['--from', "{$harvest}/images", '--to', 'frontend/static/images/banners', '--size', 'banner=1000x300:crop', '--budget', '2M']);
check('a crop box bigger than the source: exit 1, not written, named', $code === 1 && str_contains($out, 'too small for banner 1000x300 crop') && !is_file("{$project}/frontend/static/images/banners/J1/navy/main-1-banner.jpg"));
check('the landscape that fits the box is still written', is_file("{$project}/frontend/static/images/banners/J1/navy/action-1-banner.png"));
[$code, $out] = run($project, ['--from', "{$harvest}/editorial", '--to', 'frontend/static/images/icons', '--size', 'a=200x200:fit', '--size', 'b=500x500:fit', '--budget', '1M']);
check('two sizes with the same byte size: exit 1, "a copy, not a resize"', $code === 1 && str_contains($out, 'a copy, not a resize'));
check('a gif source becomes png', is_file("{$project}/frontend/static/images/icons/icon-a.png"));
[$code, $out] = run($project, ['--from', "{$harvest}/images", '--to', 'frontend/static/images/tiny', '--size', 'large=1200x1200:fit', '--budget', '10K']);
check('over the budget: exit 1, OVER named', $code === 1 && str_contains($out, 'OVER'));
// A PNG whose header says 30000x30000: GD would need about 3.6 GB to decode it.
$chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
@mkdir("{$tmp}/huge", 0777, true);
file_put_contents("{$tmp}/huge/huge.png", "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 2, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress('')) . $chunk('IEND', ''));
[$code, $out] = run($project, ['--from', "{$tmp}/huge", '--to', 'frontend/static/images/huge', '--size', 'small=300x300:crop', '--budget', '1M']);
check('a source of more than 40 million pixels: exit 1, skipped before GD decodes it', $code === 1 && str_contains($out, '30000x30000 is more than 40 million pixels'));

echo "refused destinations and input\n";
$cases = [
    'public/ folder' => ['--to', 'public/Yves/assets/images'],
    'frontend/static itself' => ['--to', 'frontend/static'],
    'a path with ..' => ['--to', 'frontend/static/../../public'],
    'a size without W x H' => ['--size', 'small=300'],
    'a budget that is no size' => ['--budget', 'lots'],
    'a top offset above 33' => ['--top-offset', '50'],
];
foreach ($cases as $name => [$flag, $value]) {
    $args = ['--from', "{$harvest}/images", '--to', $dest, '--size', 'small=300x300:crop', '--budget', '2M'];
    $at = array_search($flag, $args, true);
    if ($at === false) {
        array_push($args, $flag, $value);
    } else {
        $args[$at + 1] = $value;
    }
    [$code] = run($project, $args);
    check("{$name}: exit 2", $code === 2);
}
check('nothing written under public/', !is_dir("{$project}/public"));
[$code] = run($project, ['--from', "{$tmp}/missing", '--to', $dest, '--size', 'small=300x300', '--budget', '2M']);
check('a missing --from: exit 2', $code === 2);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

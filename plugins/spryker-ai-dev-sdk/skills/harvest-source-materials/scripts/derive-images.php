<?php

/**
 * The derivative step of the harvest-source-materials skill (§7): resizes harvested originals into
 * web-sized derivatives in the project's tracked static frontend folder, crops a portrait into a wider box
 * from the top (never through the middle), checks each written file's pixel size and byte size, and reports
 * the folder's total against the size budget.
 *
 * Usage (from the project root):
 *   php derive-images.php --from <harvest folder or file> --to frontend/static/<path> --size <name>=<W>x<H>[:crop|:fit]...
 *                         --budget <n>K|M [--top-offset <percent>] [--quality <1-100>] [--force]
 *
 * The originals are only read. The script writes only inside the project: the derivatives under --to (which
 * must be under frontend/static/), and its detail to .ai-dev/harvest-source-materials/derive-images.md. It
 * refuses to overwrite an existing derivative unless --force is given. It needs the PHP gd extension.
 *
 * A source of more than DV_MAX_PIXELS is skipped before GD decodes it (the pixel count comes from the header).
 *
 * Exit codes: 0 good; 1 findings (a source too small for a size, a source with too many pixels, equal byte sizes, a size check that failed,
 * the budget exceeded); 2 the script could not run (usage, no gd, --to outside frontend/static/, no source
 * image, no composer.json in the working folder).
 */

declare(strict_types=1);

const DV_DETAIL = '.ai-dev/harvest-source-materials/derive-images.md';
const DV_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
const DV_MAX_LINES = 12;
const DV_MAX_PIXELS = 40000000;

const DV_HELP = <<<'HELP'
Usage (from the project root):
  php derive-images.php --from <harvest folder or file> --to frontend/static/<path>
                        --size <name>=<W>x<H>[:crop|:fit] [--size …] --budget <n>K|M
                        [--top-offset <percent>] [--quality <1-100>] [--force]

For every jpg, jpeg, png, webp and gif under --from (recursively) and every --size it writes
<to>/<path below --from>/<file>-<name>.<ext> (a gif becomes png):
  fit    scaled down to fit inside W x H, aspect kept;
  crop   scaled to cover W x H, then cut to W x H: centred horizontally; vertically from the top, at
         --top-offset percent of the scaled height (default 3, range 0-33), computed in pixels — a
         portrait in a wider box keeps the head.
A source of more than 40 million pixels (read from its header by getimagesize()) is not decoded:
it is skipped with a finding.
Never upscaled: fit writes a smaller source at its own size (noted in the detail file); crop does not
write it and reports a finding. After each write the script reads the file back: its pixel size must be the one computed and
its byte size above 0; two sizes of one source with equal byte sizes are a finding.

--to must be a path below frontend/static/ (the tracked static folder; a published folder such as
public/ is refused). --budget is the size budget of the --to folder, stated before the first copy; the
total after the run is reported against it. --quality is the JPEG and WebP quality (default 82). An
existing derivative is kept (--force writes it again).

Output: at most 12 lines; the detail (each file with its size, bytes and crop offset, and the list of
cropped files to look at) goes to .ai-dev/harvest-source-materials/derive-images.md.

Exit codes: 0 good; 1 findings or the budget exceeded; 2 the script could not run.

HELP;

function dv_fail(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

function dv_bytes(string $value): ?int
{
    if (preg_match('/^(\d+(?:\.\d+)?)\s*([KMG]?)B?$/i', trim($value), $m) !== 1) {
        return null;
    }
    $factor = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3][strtoupper($m[2])];

    return (int) round((float) $m[1] * $factor);
}

function dv_human(int $bytes): string
{
    return $bytes >= 1024 ** 2 ? sprintf('%.1f MB', $bytes / 1024 ** 2) : sprintf('%.0f KB', $bytes / 1024);
}

/** @return \GdImage|null */
function dv_load(string $file, string $ext): ?GdImage
{
    $image = match ($ext) {
        'jpg', 'jpeg' => @imagecreatefromjpeg($file),
        'png' => @imagecreatefrompng($file),
        'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
        'gif' => @imagecreatefromgif($file),
        default => false,
    };

    return $image instanceof GdImage ? $image : null;
}

function dv_save(GdImage $image, string $file, string $ext, int $quality): bool
{
    @mkdir(dirname($file), 0777, true);

    return match ($ext) {
        'jpg', 'jpeg' => imagejpeg($image, $file, $quality),
        'png' => imagepng($image, $file, 6),
        'webp' => function_exists('imagewebp') && imagewebp($image, $file, $quality),
        default => false,
    };
}

/**
 * The geometry of one derivative.
 *
 * @return array{w: int, h: int, srcX: int, srcY: int, srcW: int, srcH: int, offset: int, small: bool}
 */
function dv_geometry(int $sw, int $sh, int $bw, int $bh, string $mode, float $topPercent): array
{
    if ($mode === 'fit') {
        $scale = min($bw / $sw, $bh / $sh, 1.0);

        return ['w' => max(1, (int) round($sw * $scale)), 'h' => max(1, (int) round($sh * $scale)), 'srcX' => 0, 'srcY' => 0, 'srcW' => $sw, 'srcH' => $sh, 'offset' => 0, 'small' => $sw < $bw && $sh < $bh];
    }
    $scale = max($bw / $sw, $bh / $sh);
    if ($scale > 1.0) {
        return ['w' => $bw, 'h' => $bh, 'srcX' => 0, 'srcY' => 0, 'srcW' => $sw, 'srcH' => $sh, 'offset' => 0, 'small' => true];
    }
    // The part of the source that maps onto the box, in source pixels.
    $srcW = (int) round($bw / $scale);
    $srcH = (int) round($bh / $scale);
    $srcX = (int) floor(($sw - $srcW) / 2);
    $offset = 0;
    if ($sh > $srcH) {
        $offset = min($sh - $srcH, (int) round($sh * $topPercent / 100));
    }

    return ['w' => $bw, 'h' => $bh, 'srcX' => max(0, $srcX), 'srcY' => $offset, 'srcW' => min($srcW, $sw), 'srcH' => min($srcH, $sh), 'offset' => (int) round($offset * $scale), 'small' => false];
}

/**
 * @param list<string> $lines
 * @param list<string> $detail
 */
function dv_finish(string $root, array $lines, array $detail, int $exit): int
{
    @mkdir(dirname($root . '/' . DV_DETAIL), 0777, true);
    file_put_contents($root . '/' . DV_DETAIL, '# harvest-source-materials derive-images — ' . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", array_merge($lines, $detail))) . "\n");
    if (count($lines) > DV_MAX_LINES - 1) {
        $more = count($lines) - (DV_MAX_LINES - 2);
        $lines = array_slice($lines, 0, DV_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in " . DV_DETAIL;
    }
    echo implode("\n", $lines) . "\ndetail: " . DV_DETAIL . "\n";

    return $exit;
}

/**
 * @param list<string> $argv
 */
function dv_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo DV_HELP;

        return $args === [] ? 2 : 0;
    }
    $o = ['from' => null, 'to' => null, 'budget' => null, 'top-offset' => '3', 'quality' => '82', 'force' => false, 'sizes' => []];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $key = substr($args[$i], 2);
        if ($args[$i] === '--size' && isset($args[$i + 1])) {
            $o['sizes'][] = $args[++$i];
        } elseif ($args[$i] === '--force') {
            $o['force'] = true;
        } elseif (str_starts_with($args[$i], '--') && in_array($key, ['from', 'to', 'budget', 'top-offset', 'quality'], true) && isset($args[$i + 1])) {
            $o[$key] = $args[++$i];
        } else {
            return dv_fail("Unknown or incomplete argument {$args[$i]}. Run: php derive-images.php --help");
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        return dv_fail("No composer.json in {$root}: run from the project root.");
    }
    if (!extension_loaded('gd')) {
        return dv_fail('derive-images.php needs the PHP gd extension (php -m lists gd).');
    }
    if ($o['from'] === null || $o['to'] === null || $o['budget'] === null || $o['sizes'] === []) {
        return dv_fail('--from, --to, --budget and at least one --size are required.');
    }
    $to = trim(str_replace('\\', '/', $o['to']), '/');
    if (str_contains($to, '..') || !str_starts_with($to . '/', 'frontend/static/') || $to === 'frontend/static') {
        return dv_fail("--to {$o['to']} must be a folder below frontend/static/ (the tracked static folder), never a published folder such as public/.");
    }
    $budget = dv_bytes($o['budget']);
    if ($budget === null || $budget <= 0) {
        return dv_fail("--budget {$o['budget']} is not a size such as 15M or 800K.");
    }
    $top = (float) $o['top-offset'];
    if (!is_numeric($o['top-offset']) || $top < 0 || $top > 33) {
        return dv_fail("--top-offset {$o['top-offset']} is not a percent between 0 and 33.");
    }
    $quality = (int) $o['quality'];
    if ($quality < 1 || $quality > 100) {
        return dv_fail("--quality {$o['quality']} is not between 1 and 100.");
    }
    $sizes = [];
    foreach ($o['sizes'] as $spec) {
        if (preg_match('/^([a-z][a-z0-9-]*)=(\d+)x(\d+)(?::(crop|fit))?$/', $spec, $m) !== 1 || (int) $m[2] < 1 || (int) $m[3] < 1) {
            return dv_fail("--size {$spec} is not <name>=<W>x<H>[:crop|:fit], e.g. small=300x300:crop");
        }
        $sizes[$m[1]] = ['w' => (int) $m[2], 'h' => (int) $m[3], 'mode' => $m[4] ?? 'fit'];
    }
    $from = realpath(str_starts_with($o['from'], '/') ? $o['from'] : $root . '/' . $o['from']);
    if ($from === false) {
        return dv_fail("--from {$o['from']}: no such file or folder.");
    }
    $sources = [];
    if (is_file($from)) {
        $sources[basename($from)] = $from;
    } else {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), DV_EXTENSIONS, true)) {
                $sources[substr($file->getPathname(), strlen($from) + 1)] = $file->getPathname();
            }
        }
    }
    ksort($sources);
    if ($sources === []) {
        return dv_fail("--from {$o['from']}: no jpg, jpeg, png, webp or gif file.");
    }

    $written = 0;
    $kept = 0;
    $findings = [];
    $detail = [];
    $cropped = [];
    foreach ($sources as $rel => $path) {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $outExt = $ext === 'gif' ? 'png' : ($ext === 'jpeg' ? 'jpg' : $ext);
        $info = @getimagesize($path);
        // The pixel count from the header, before GD decodes the image into memory.
        if (is_array($info) && (int) $info[0] * (int) $info[1] > DV_MAX_PIXELS) {
            $findings[] = "{$rel}: {$info[0]}x{$info[1]} is more than " . (DV_MAX_PIXELS / 1000000) . ' million pixels — skipped, not decoded';
            continue;
        }
        $image = is_array($info) ? dv_load($path, $ext) : null;
        if ($image === null) {
            $findings[] = "{$rel}: not a readable image — skipped";
            continue;
        }
        [$sw, $sh] = [imagesx($image), imagesy($image)];
        $bytesBySize = [];
        foreach ($sizes as $name => $size) {
            $dirRel = dirname($rel) === '.' ? '' : dirname($rel) . '/';
            $target = "{$to}/{$dirRel}" . pathinfo($rel, PATHINFO_FILENAME) . "-{$name}.{$outExt}";
            $g = dv_geometry($sw, $sh, $size['w'], $size['h'], $size['mode'], $top);
            if ($g['small'] && $size['mode'] === 'crop') {
                $findings[] = "{$rel}: {$sw}x{$sh} is too small for {$name} {$size['w']}x{$size['h']} crop — not upscaled, not written";
                continue;
            }
            if (is_file("{$root}/{$target}") && !$o['force']) {
                $kept++;
                $bytesBySize[$name] = (int) filesize("{$root}/{$target}");
                $detail[] = "kept (exists): {$target}";
                continue;
            }
            $out = imagecreatetruecolor($g['w'], $g['h']);
            if ($outExt !== 'jpg') {
                imagealphablending($out, false);
                imagesavealpha($out, true);
                imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            }
            imagecopyresampled($out, $image, 0, 0, $g['srcX'], $g['srcY'], $g['w'], $g['h'], $g['srcW'], $g['srcH']);
            if (!dv_save($out, "{$root}/{$target}", $outExt, $quality)) {
                $findings[] = "{$target}: could not be written";
                continue;
            }
            clearstatcache(true, "{$root}/{$target}");
            $check = @getimagesize("{$root}/{$target}");
            $bytes = (int) filesize("{$root}/{$target}");
            if (!is_array($check) || $check[0] !== $g['w'] || $check[1] !== $g['h'] || $bytes === 0) {
                $findings[] = "{$target}: read back as " . (is_array($check) ? "{$check[0]}x{$check[1]}" : 'unreadable') . ", {$bytes} bytes — expected {$g['w']}x{$g['h']}";
            }
            $written++;
            $bytesBySize[$name] = $bytes;
            $crop = $size['mode'] === 'crop' && ($g['srcW'] < $sw || $g['srcH'] < $sh);
            $detail[] = "written: {$target} — {$g['w']}x{$g['h']}, {$bytes} bytes, from {$sw}x{$sh}" . ($crop ? ", crop from x {$g['srcX']} y {$g['srcY']} (source px)" : '') . ($g['small'] ? ' — own size: the source is smaller than the box, not upscaled' : '');
            if ($crop) {
                $cropped[] = $target;
            }
        }
        $names = array_keys($bytesBySize);
        for ($a = 0; $a < count($names); $a++) {
            for ($b = $a + 1; $b < count($names); $b++) {
                if ($bytesBySize[$names[$a]] === $bytesBySize[$names[$b]]) {
                    $findings[] = "{$rel}: {$names[$a]} and {$names[$b]} have the same byte size ({$bytesBySize[$names[$a]]}) — a copy, not a resize";
                }
            }
        }
    }

    $total = 0;
    if (is_dir("{$root}/{$to}")) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$to}", FilesystemIterator::SKIP_DOTS)) as $file) {
            $total += $file->isFile() ? $file->getSize() : 0;
        }
    }
    $over = $total > $budget;
    $sizeText = implode(', ', array_map(static fn (string $n, array $s): string => "{$n} {$s['w']}x{$s['h']} {$s['mode']}", array_keys($sizes), $sizes));
    $lines = [
        "derive-images: {$written} file(s) written, {$kept} kept (exist) — " . count($sources) . " source(s), sizes {$sizeText}" . (array_filter($sizes, static fn (array $s): bool => $s['mode'] === 'crop') !== [] ? " (crop top offset {$top}%)" : ''),
        "total: {$to} " . dv_human($total) . ' of budget ' . dv_human($budget) . ($over ? ' — OVER: carry it to the final review' : ''),
    ];
    if ($cropped !== []) {
        $lines[] = 'cropped: ' . count($cropped) . ' file(s), listed in the detail file — look at each one (head, face, feet) before you place it';
    }
    $lines[] = $findings === [] ? 'findings: none' : 'findings: ' . count($findings);
    foreach ($findings as $finding) {
        $lines[] = "  {$finding}";
    }
    $detail = array_merge($detail, array_map(static fn (string $c): string => "look at: {$c}", $cropped));

    return dv_finish($root, $lines, $detail, $findings === [] && !$over ? 0 : 1);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(dv_main($argv));
}

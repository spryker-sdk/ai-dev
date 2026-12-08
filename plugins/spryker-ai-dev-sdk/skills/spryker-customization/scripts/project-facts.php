<?php

/**
 * Facts of the project that a run reads before it plans files.
 *
 * Usage (from the project root):
 *   php project-facts.php namespace
 *
 * namespace: prints the `## Namespace resolution` block of spryker-customization Step 3 from
 * `KernelConstants::PROJECT_NAMESPACES` in config/Shared/config_default.php, and writes it to
 * .ai-dev/namespace-resolution.md. The target is the first listed namespace that has a src/<Ns>/
 * folder. The evidence line counts the PHP files of that namespace that extend a `Pyz` class.
 *
 * Exit codes: 0 the list was read and the target found; 1 no list in the config, Pyz is the target;
 * 2 usage, or not the project root (no composer.json).
 */

declare(strict_types=1);

/**
 * True when the class extends a name that a `use Pyz\...` line imports (with or without an alias).
 */
function pf_extends_used_pyz(string $text): bool
{
    if (!preg_match('/\bextends\s+(\w+)/', $text, $e)) {
        return false;
    }
    preg_match_all('/\buse\s+Pyz\\\\[\w\\\\]*?(\w+)(?:\s+as\s+(\w+))?;/', $text, $uses, PREG_SET_ORDER);
    foreach ($uses as $use) {
        if (($use[2] ?? $use[1]) === $e[1]) {
            return true;
        }
    }

    return false;
}

function pf_namespace(string $root): int
{
    $config = 'config/Shared/config_default.php';
    $code = is_file($root . '/' . $config) ? (string) file_get_contents($root . '/' . $config) : '';
    $listed = [];
    if (preg_match('/KernelConstants::PROJECT_NAMESPACES\]\s*=\s*(?:\[|array\()(.*?)(?:\]|\))\s*;/s', $code, $m)) {
        preg_match_all('/[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/', $m[1], $names);
        $listed = $names[1];
    }
    $target = 'Pyz';
    foreach ($listed as $ns) {
        if (is_dir($root . '/src/' . $ns)) {
            $target = $ns;
            break;
        }
    }
    $extending = 0;
    $total = 0;
    if ($target !== 'Pyz' && is_dir($root . '/src/' . $target)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src/' . $target, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $total++;
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match('/\bextends\s+\\\\?Pyz\\\\/', $text) || pf_extends_used_pyz($text)) {
                $extending++;
            }
        }
    }
    $block = "## Namespace resolution\n\n"
        . 'PROJECT_NAMESPACES = [' . ($listed === [] ? 'not found' : "'" . implode("', '", $listed) . "'") . "]   ({$config})\n"
        . "Target for ALL new/edited project files: src/{$target}/\n"
        . ($target === 'Pyz' ? "Evidence: no project namespace other than Pyz has a src/ folder\n" : "Evidence: grep 'extends' src/{$target}/** -> {$extending}/{$total} are {$target}\\X extends Pyz\\X\n");
    @mkdir($root . '/.ai-dev', 0775, true);
    file_put_contents($root . '/.ai-dev/namespace-resolution.md', $block);
    echo $block;

    return $listed === [] ? 1 : 0;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    if (($argv[1] ?? '') === '--help' || ($argv[1] ?? '') === '-h') {
        echo "Usage (from the project root): php project-facts.php namespace\n";
        exit(0);
    }
    $root = (string) realpath((string) getcwd());
    if (($argv[1] ?? '') !== 'namespace' || !is_file($root . '/composer.json')) {
        fwrite(STDERR, "Usage (from the project root): php project-facts.php namespace\n");
        exit(2);
    }
    exit(pf_namespace($root));
}

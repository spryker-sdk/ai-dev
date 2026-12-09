<?php

/**
 * Facts of the project that a run reads before it plans files.
 *
 * Usage (from the project root):
 *   php project-facts.php namespace
 *
 * namespace: prints the `## Namespace resolution` block of spryker-customization Step 3 from
 * `KernelConstants::PROJECT_NAMESPACES` in config/Shared/config_default.php, and writes it to
 * .ai-dev/namespace-resolution.md. Comments are removed first and the last assignment counts. The
 * target is the first listed namespace that has a src/<Ns>/ folder. The evidence line counts the PHP
 * files of that namespace that extend a `Pyz` class, or names the other src/ folders when Pyz is the
 * target.
 *
 * Exit codes: 0 the list was read and the target found; 1 no list in the config, or a list that is
 * not a plain list of names (for example built from getenv()), Pyz is the target then; 2 usage, not
 * the project root (no composer.json), or .ai-dev resolves outside the project root.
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

/** PHP code without comments; strings stay. */
function pf_strip_comments(string $code): string
{
    $out = '';
    foreach (token_get_all($code) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }

    return $out;
}

function pf_namespace(string $root): int
{
    $config = 'config/Shared/config_default.php';
    $code = is_file($root . '/' . $config) ? pf_strip_comments((string) file_get_contents($root . '/' . $config)) : '';
    $listed = [];
    $uncertain = null;
    if (preg_match_all('/KernelConstants::PROJECT_NAMESPACES\]\s*=\s*([^;]*);/s', $code, $all)) {
        $value = trim((string) end($all[1]));
        if (preg_match('/^(?:\[|array\()\s*((?:[\'"][A-Za-z_][A-Za-z0-9_]*[\'"]\s*,?\s*)*)(?:\]|\))$/s', $value, $m)) {
            preg_match_all('/[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/', $m[1], $names);
            $listed = $names[1];
        } else {
            $uncertain = $value;
        }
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
    $others = [];
    foreach (glob($root . '/src/*', GLOB_ONLYDIR) ?: [] as $folder) {
        $name = basename($folder);
        if (!in_array($name, ['Pyz', 'Orm', 'Generated'], true) && preg_match('/^[A-Z][A-Za-z0-9_]*$/', $name)) {
            $others[] = $name;
        }
    }
    if ($target !== 'Pyz') {
        $evidence = "Evidence: grep 'extends' src/{$target}/** -> {$extending}/{$total} are {$target}\\X extends Pyz\\X";
    } elseif ($uncertain !== null) {
        $evidence = "Evidence: the list is not a plain list of names ({$uncertain}); it cannot be read with certainty";
    } elseif ($listed !== [] && $others !== []) {
        $evidence = 'Evidence: Pyz is listed first; ' . implode(', ', array_map(static fn (string $n): string => "src/{$n}/", $others)) . ' exist(s)';
    } elseif ($others !== []) {
        $evidence = 'Evidence: no list read; ' . implode(', ', array_map(static fn (string $n): string => "src/{$n}/", $others)) . ' exist(s)';
    } else {
        $evidence = 'Evidence: no project namespace other than Pyz has a src/ folder';
    }
    $block = "## Namespace resolution\n\n"
        . 'PROJECT_NAMESPACES = [' . ($listed === [] ? ($uncertain !== null ? 'not readable' : 'not found') : "'" . implode("', '", $listed) . "'") . "]   ({$config})\n"
        . "Target for ALL new/edited project files: src/{$target}/\n"
        . $evidence . "\n";
    $real = realpath($root . '/.ai-dev');
    $realRoot = (string) (realpath($root) ?: $root);
    if (($real === false && is_link($root . '/.ai-dev')) || ($real !== false && !str_starts_with($real . '/', $realRoot . '/'))) {
        fwrite(STDERR, ".ai-dev resolves outside the project root: refused; nothing written\n");

        return 2;
    }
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

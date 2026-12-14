<?php

/**
 * Facts of the project that a run reads before it plans files.
 *
 * Usage (from the project root):
 *   php project-facts.php namespace
 *
 * namespace: prints the `## Namespace resolution` block of spryker-customization Step 3 from
 * `KernelConstants::PROJECT_NAMESPACES` in config/Shared/config_default.php, and writes it to
 * .ai-dev/namespace-resolution.md. The config is read with the PHP tokenizer, in order: the last
 * plain assignment counts, and `[] = '<Name>'` appends. The
 * target is the first listed namespace that has a src/<Ns>/ folder. The evidence line counts the PHP
 * files of that namespace that extend a `Pyz` class, or names the other src/ folders when Pyz is the
 * target.
 *
 * Exit codes: 0 the list was read and the target found; 1 no list in the config, or a form that
 * cannot be evaluated (a call such as explode(getenv()), an assignment inside an `if`); the line is
 * named and Pyz is the target then; 2 usage, not the project root (no composer.json), or the file to
 * write is a symlink or resolves outside the project root.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-upgrade/scripts/bootstrap.php';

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
    // Read with the tokenizer, in order: the last plain assignment, then the appended names. A form
    // that cannot be evaluated (a call, an assignment inside a block) makes the list uncertain.
    $read = spryker_upgrade_read_project_namespaces(is_file($root . '/' . $config) ? (string) file_get_contents($root . '/' . $config) : '');
    $uncertain = $read['uncertain'];
    $listed = $uncertain === null ? $read['list'] : [];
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
        $evidence = "Evidence: PROJECT_NAMESPACES cannot be read with certainty ({$uncertain} of {$config}); set the target by hand";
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
    $unsafe = spryker_upgrade_outside_root($root, $root . '/.ai-dev/namespace-resolution.md');
    if ($unsafe !== null) {
        fwrite(STDERR, $unsafe . ": refused; nothing written\n");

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

<?php

/**
 * The new-component generator of the yves-atomic-frontend skill: writes a new Yves component (Twig, SCSS,
 * index.ts and, for an interactive component, the TS class) from the skill's templates
 * (templates/component/*.tpl), after it checks that the name shadows no component of the same tier.
 *
 * Usage (from the project root):
 *   php new-component.php --module <Module> --tier atoms|molecules|organisms --name <kebab-name> [--ts]
 *                         [--namespace <Ns>] [--force]
 *
 * The script writes only inside the project (src/<Ns>/Yves/<Module>/Theme/default/components/<tier>/<name>/),
 * and its detail to .ai-dev/yves-atomic-frontend/new-component.md. It refuses to overwrite an existing
 * component folder unless --force is given. It runs no npm or console command.
 *
 * Exit codes: 0 written; 1 refused (the name shadows a component, the folder exists) or the files are
 * written but the namespace is not in the builder's sources; 2 the script could not run (usage, an invalid
 * name, no composer.json in the working folder).
 */

declare(strict_types=1);

const NC_DETAIL = '.ai-dev/yves-atomic-frontend/new-component.md';
const NC_TEMPLATES = __DIR__ . '/../templates/component';
const NC_TIERS = ['atoms', 'molecules', 'organisms'];
const NC_MAX_LINES = 12;

const NC_HELP = <<<'HELP'
Usage (from the project root):
  php new-component.php --module <Module> --tier atoms|molecules|organisms --name <kebab-name> [--ts]
                        [--namespace <Ns>] [--force]

Writes src/<Ns>/Yves/<Module>/Theme/default/components/<tier>/<name>/:
  <name>.twig   extends model('component'); config.name = <name> (and config.tag = <name> with --ts),
                data and attributes defines, a body block
  <name>.scss   the mixin <module-kebab>-<name>($name: '.<name>') with @content, and its trailing @include
  <name>.ts     with --ts only: the class <Name> extends ShopUi/models/component, set up in init()
  index.ts      imports the SCSS; with --ts also registers '<name>' with a lazy import of './<name>'

Before it writes, the script refuses when:
  - a component <tier>/<name> exists in vendor/ (any module): a new one would shadow it — pick another
    name, or override the core component instead;
  - a project namespace already has <tier>/<name> in another module: edit those files instead;
  - the target folder exists (--force replaces its files).
<Ns>: --namespace, else the first entry of KernelConstants::PROJECT_NAMESPACES in
config/Shared/config_default.php, else Pyz. For a namespace other than Pyz the script checks that
frontend/yves.settings.mts and tsconfig.yves.json name ./src/<Ns>/Yves (configure-codebase skill).

Output: at most 12 lines; the detail goes to .ai-dev/yves-atomic-frontend/new-component.md.

Exit codes: 0 written; 1 refused, or written with the namespace missing from the builder's sources; 2 the
script could not run.

HELP;

function nc_fail(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

function nc_project_namespace(string $root): string
{
    $source = @file_get_contents($root . '/config/Shared/config_default.php');
    if (is_string($source) && preg_match('/KernelConstants::PROJECT_NAMESPACES\]\s*=\s*(?:\[|array\()\s*[\'"]([A-Za-z][A-Za-z0-9]*)[\'"]/', $source, $m) === 1) {
        return $m[1];
    }

    return 'Pyz';
}

function nc_render(string $template, array $values): string
{
    return strtr((string) file_get_contents(NC_TEMPLATES . '/' . $template), $values);
}

function nc_kebab(string $camel): string
{
    return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $camel));
}

/**
 * @param list<string> $lines
 * @param list<string> $detail
 */
function nc_finish(string $root, array $lines, array $detail, int $exit): int
{
    @mkdir(dirname($root . '/' . NC_DETAIL), 0777, true);
    file_put_contents($root . '/' . NC_DETAIL, '# yves-atomic-frontend new-component — ' . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", array_merge($lines, $detail))) . "\n");
    if (count($lines) > NC_MAX_LINES - 1) {
        $more = count($lines) - (NC_MAX_LINES - 2);
        $lines = array_slice($lines, 0, NC_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in " . NC_DETAIL;
    }
    echo implode("\n", $lines) . "\ndetail: " . NC_DETAIL . "\n";

    return $exit;
}

/**
 * @return list<string> project-relative folders of <tier>/<name> components
 */
function nc_find(string $root, string $pattern): array
{
    $found = glob($root . '/' . $pattern, GLOB_ONLYDIR) ?: [];
    sort($found);

    return array_map(static fn (string $p): string => substr($p, strlen($root) + 1), $found);
}

/**
 * @param list<string> $argv
 */
function nc_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo NC_HELP;

        return $args === [] ? 2 : 0;
    }
    $o = ['module' => null, 'tier' => null, 'name' => null, 'namespace' => null, 'ts' => false, 'force' => false];
    $values = ['--module' => 'module', '--tier' => 'tier', '--name' => 'name', '--namespace' => 'namespace'];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if (isset($values[$arg]) && isset($args[$i + 1])) {
            $o[$values[$arg]] = $args[++$i];
        } elseif ($arg === '--ts' || $arg === '--force') {
            $o[substr($arg, 2)] = true;
        } else {
            return nc_fail("Unknown or incomplete argument {$arg}. Run: php new-component.php --help");
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        return nc_fail("No composer.json in {$root}: run from the project root.");
    }
    foreach (['module', 'namespace'] as $name) {
        if ($o[$name] !== null && preg_match('/^[A-Z][A-Za-z0-9]*$/', $o[$name]) !== 1) {
            return nc_fail("--{$name} {$o[$name]} is not CamelCase.");
        }
    }
    if ($o['module'] === null || $o['tier'] === null || $o['name'] === null) {
        return nc_fail('--module, --tier and --name are required.');
    }
    if (!in_array($o['tier'], NC_TIERS, true)) {
        return nc_fail("--tier {$o['tier']} is not one of " . implode(', ', NC_TIERS) . '.');
    }
    if (preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/', $o['name']) !== 1) {
        return nc_fail("--name {$o['name']} must be kebab-case with at least one dash (a custom element name), e.g. loyalty-badge.");
    }
    $ns = $o['namespace'] ?? nc_project_namespace($root);
    [$module, $tier, $name] = [$o['module'], $o['tier'], $o['name']];
    $folder = "src/{$ns}/Yves/{$module}/Theme/default/components/{$tier}/{$name}";

    $core = nc_find($root, "vendor/*/*/src/*/Yves/*/Theme/default/components/{$tier}/{$name}");
    if ($core !== []) {
        return nc_finish($root, ["refused: {$tier}/{$name} exists in vendor ({$core[0]}) — a new component of that name shadows it; pick another name, or override the core component (SKILL.md, Override or extend)"], array_map(static fn (string $p): string => "core: {$p}", $core), 1);
    }
    $project = array_values(array_filter(nc_find($root, "src/*/Yves/*/Theme/default/components/{$tier}/{$name}"), static fn (string $p): bool => $p !== $folder));
    if ($project !== []) {
        return nc_finish($root, ["refused: the project already has {$tier}/{$name} at {$project[0]} — edit those files"], array_map(static fn (string $p): string => "project: {$p}", $project), 1);
    }
    if (is_dir($root . '/' . $folder) && !$o['force']) {
        return nc_finish($root, ["refused: {$folder} exists — edit it, or --force replaces its files"], [], 1);
    }

    $values = [
        '{{NAME}}' => $name,
        '{{CLASS}}' => str_replace(' ', '', ucwords(str_replace('-', ' ', $name))),
        '{{MIXIN}}' => nc_kebab($module) . '-' . $name,
        '{{GLOSSARY}}' => str_replace('-', '_', $name),
    ];
    $files = [
        "{$name}.twig" => nc_render($o['ts'] ? 'component.twig.tpl' : 'component-css.twig.tpl', $values),
        "{$name}.scss" => nc_render('component.scss.tpl', $values),
        'index.ts' => nc_render($o['ts'] ? 'index.ts.tpl' : 'index-css.ts.tpl', $values),
    ];
    if ($o['ts']) {
        $files["{$name}.ts"] = nc_render('component.ts.tpl', $values);
    }
    @mkdir($root . '/' . $folder, 0777, true);
    foreach ($files as $file => $content) {
        file_put_contents("{$root}/{$folder}/{$file}", $content);
    }

    $exit = 0;
    $lines = [
        "component: {$folder}/ — " . implode(', ', array_keys($files)) . ($o['ts'] ? " (tag {$name}, class {$values['{{CLASS}}']})" : ' (CSS only, tag div)'),
        "mixin: {$values['{{MIXIN}}']}; no {$tier}/{$name} in vendor or another project module",
    ];
    if ($o['ts']) {
        $lines[] = "glossary: {$values['{{GLOSSARY}}']}.trigger is used by the Twig file — add its translations or change the key";
    }
    if ($ns !== 'Pyz') {
        $missing = [];
        foreach (['frontend/yves.settings.mts', 'tsconfig.yves.json'] as $config) {
            $text = @file_get_contents($root . '/' . $config);
            if (!is_string($text) || !str_contains($text, "src/{$ns}/Yves")) {
                $missing[] = $config;
            }
        }
        if ($missing !== []) {
            $lines[] = "builder: ./src/{$ns}/Yves is not in " . implode(' and ', $missing) . ' — the component builds only once it is added (configure-codebase)';
            $exit = 1;
        }
    }
    $lines[] = 'next: docker/sdk cli npm run yves, then render the page';

    return nc_finish($root, $lines, array_map(static fn (string $f): string => "written: {$folder}/{$f}", array_keys($files)), $exit);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(nc_main($argv));
}

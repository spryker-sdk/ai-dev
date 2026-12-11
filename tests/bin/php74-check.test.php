<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

// Test for bin/php74-check.php. The fixtures are inline; the directory cases write to a temporary directory.

const CHECK_SCRIPT = __DIR__ . '/../../bin/php74-check.php';

$failures = 0;
$count = 0;

function check(string $name, bool $ok, string $output = ''): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";

    if (!$ok) {
        $failures++;
        echo '         ' . str_replace("\n", "\n         ", trim($output)) . "\n";
    }
}

/**
 * @param array<string> $arguments
 *
 * @return array{0: int, 1: string} exit code and output
 */
function runCheck(array $arguments, ?string $stdin = null): array
{
    $command = array_merge([PHP_BINARY, CHECK_SCRIPT], $arguments);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], (string)$stdin);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

/**
 * @param array<string> $options
 *
 * @return array{0: int, 1: string} exit code and output
 */
function checkSource(string $source, array $options = []): array
{
    return runCheck(array_merge(['--stdin', '--name', 'fixture.php'], $options), "<?php\n" . $source);
}

// Each PHP 8.x feature is a finding with its line. The source starts on line 2, after "<?php".
$features = [
    'nullsafe method call' => ['$a?->b();', 'fixture.php:2: nullsafe operator ?->'],
    'nullsafe property fetch' => ['$c = $a?->b;', 'fixture.php:2: nullsafe operator ?->'],
    'match' => ["\$x = match (\$a) {\n    1 => 2,\n    default => 3,\n};", 'fixture.php:2: match expression'],
    'named argument' => ['f(a: 1);', 'fixture.php:2: named argument a:'],
    'union type' => ['function f(int|string $a) {}', 'fixture.php:2: union type'],
    'intersection type' => ['function f(A&B $a) {}', 'fixture.php:2: intersection type'],
    'mixed parameter type' => ['function f(mixed $a) {}', 'fixture.php:2: type mixed'],
    'mixed return type' => ['function f(): mixed {}', 'fixture.php:2: type mixed'],
    'static return type' => ['class A { public function f(): static {} }', 'fixture.php:2: type static'],
    'never return type' => ['function f(): never {}', 'fixture.php:2: type never'],
    'standalone null type' => ['function f(): null {}', 'fixture.php:2: type null'],
    'standalone false type' => ['function f(): false {}', 'fixture.php:2: type false'],
    'constructor property promotion' => ['class A { public function __construct(private int $a) {} }', 'fixture.php:2: constructor property promotion'],
    'readonly property' => ['class A { public readonly int $a; }', 'fixture.php:2: readonly property'],
    'readonly class' => ['readonly class A {}', 'fixture.php:2: readonly class'],
    'enum' => ["enum Suit\n{\n    case Hearts;\n}", 'fixture.php:2: enum'],
    'attribute on the same line as code' => ['#[Foo] function f() {}', 'fixture.php:2: attribute'],
    'attribute on a parameter' => ['function f(#[Foo] $a) {}', 'fixture.php:2: attribute'],
    'first-class callable' => ['$f = strlen(...);', 'fixture.php:2: first-class callable'],
    'new in a parameter default' => ['function f($a = new A()) {}', 'fixture.php:2: new in an initializer'],
    'new in a constant' => ['const A = new B();', 'fixture.php:2: new in an initializer'],
    'throw as an expression' => ['$a = $b ?? throw new E();', 'fixture.php:2: throw as an expression'],
    'throw in an arrow function' => ['$f = fn () => throw new E();', 'fixture.php:2: throw as an expression'],
    'catch without a variable' => ['try {} catch (E) {}', 'fixture.php:2: catch without a variable'],
    'trailing comma in a parameter list' => ["function f(\n    \$a,\n    \$b,\n) {}", 'fixture.php:2: trailing comma in a parameter list'],
    'trailing comma in a closure use list' => ['$f = function () use ($a, $b,) {};', 'fixture.php:2: trailing comma in a closure use list'],
    '::class on an object' => ['$c = $o::class;', 'fixture.php:2: ::class on an object'],
    'explicit octal literal' => ['$a = 0o17;', 'fixture.php:2: explicit octal literal 0o17'],
    'reserved keyword in a namespace name' => ['namespace App\\List;', 'fixture.php:2: reserved keyword "List"'],
    'typed class constant' => ['class A { const int X = 1; }', 'fixture.php:2: typed class constant'],
    'final class constant' => ['class A { final const X = 1; }', 'fixture.php:2: final class constant'],
    'dynamic class constant fetch' => ['$a = A::{$name};', 'fixture.php:2: dynamic class constant fetch'],
    'constant in a trait' => ['trait T { const X = 1; }', 'fixture.php:2: constant in a trait'],
    'property hooks' => ['class A { public int $x { get => 1; } }', 'fixture.php:2: property hooks'],
    'asymmetric visibility' => ['class A { public private(set) int $x; }', 'fixture.php:2: asymmetric visibility'],
    'new without parentheses' => ['new A()->b();', 'fixture.php:2: new without parentheses'],
    'pipe operator' => ['$a = $b |> strlen(...);', 'fixture.php:2: pipe operator'],
    'str_contains' => ['$a = str_contains($b, "c");', 'fixture.php:2: function str_contains() (PHP 8.0)'],
    'str_starts_with' => ['$a = \\str_starts_with($b, "c");', 'fixture.php:2: function str_starts_with() (PHP 8.0)'],
    'array_is_list in a namespace' => ["namespace App;\n\$a = array_is_list(\$b);", 'fixture.php:3: function array_is_list() (PHP 8.1)'],
    'json_validate' => ['json_validate($a);', 'fixture.php:2: function json_validate() (PHP 8.3)'],
    'array_find' => ['array_find($a, $f);', 'fixture.php:2: function array_find() (PHP 8.4)'],
    'Stringable type' => ['function f(Stringable $a) {}', 'fixture.php:2: class Stringable (PHP 8.0)'],
    'WeakMap' => ['$m = new \\WeakMap();', 'fixture.php:2: class WeakMap (PHP 8.0)'],
    'ValueError catch' => ['try {} catch (ValueError $e) {}', 'fixture.php:2: class ValueError (PHP 8.0)'],
    'Random namespace through use' => ["use Random\\Randomizer;\n\$r = new Randomizer();", 'fixture.php:3: class Random\\Randomizer (PHP 8.2)'],
    'ReflectionEnum' => ['$r = new ReflectionEnum($a);', 'fixture.php:2: class ReflectionEnum (PHP 8.1)'],
    'ReflectionClass::isEnum' => ['$r->isEnum();', 'fixture.php:2: method ReflectionClass::isEnum()'],
];

foreach ($features as $name => [$source, $expected]) {
    [$exitCode, $output] = checkSource($source);
    check($name . ' is a finding', $exitCode === 1 && str_contains($output, $expected) && str_contains($output, 'php74-check: FOUND'), $output);
}

// A file that only uses PHP 7.4 features passes.
$clean = <<<'PHP'
namespace App\Model;

use InvalidArgumentException;

final class Basket
{
    private ?string $name = null;

    /** @var array<int> */
    private array $items = [];

    public static function create(int ...$items): self
    {
        $basket = new self();
        $basket->items = [...$items, ...[1, 2]];

        return $basket;
    }

    public function total(): int
    {
        $this->name ??= 'basket';
        $double = fn (int $item): int => $item * 2;

        return array_sum(array_map($double, $this->items)) + 1_000;
    }

    public function first(): ?int
    {
        return $this->items[array_key_first($this->items)] ?? null;
    }

    public function check(iterable $values, object $context, callable $callback): void
    {
        try {
            $callback(...$values);
        } catch (InvalidArgumentException | \RuntimeException $exception) {
            throw $exception;
        }
    }
}

$basket = (new Basket())->total();
$closure = static function () use ($basket): int {
    return $basket;
};
f(1, 2, );
#[\ReturnTypeWillChange]
function g(): void
{
}
PHP;
[$exitCode, $output] = checkSource($clean);
check('a PHP 7.4 file passes', $exitCode === 0 && str_contains($output, 'php74-check: OK 1 file(s)'), $output);

// A guarded polyfill in the same file makes the call pass; verbose mode shows it.
$polyfilled = <<<'PHP'
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

$a = str_contains('abc', 'b');
PHP;
[$exitCode, $output] = checkSource($polyfilled);
check('a guarded polyfill in the same file passes', $exitCode === 0 && str_contains($output, 'php74-check: OK'), $output);
[$exitCode, $output] = checkSource($polyfilled, ['-v']);
check('verbose mode shows the polyfilled call', $exitCode === 0 && str_contains($output, 'fixture.php:9: polyfilled: function str_contains()'), $output);

// A polyfill without the function_exists() guard does not count.
[$exitCode, $output] = checkSource("function str_contains(string \$a, string \$b): bool { return true; }\n\$a = str_contains('a', 'b');");
check('an unguarded definition is no polyfill', $exitCode === 1 && str_contains($output, 'fixture.php:3: function str_contains()'), $output);

// A runtime check guards the call.
$guarded = <<<'PHP'
$a = function_exists('array_is_list') && array_is_list($b);
$c = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : null;
if (PHP_VERSION_ID >= 80100 && $reflection->isEnum()) {
}
if (class_exists(\WeakMap::class)) {
    $map = new \WeakMap();
}
PHP;
[$exitCode, $output] = checkSource($guarded);
check('a use guarded by a runtime check passes', $exitCode === 0, $output);
[$exitCode, $output] = checkSource($guarded, ['-v']);
check('verbose mode shows the guarded use', str_contains($output, 'fixture.php:2: guarded by a runtime check: function array_is_list()'), $output);
[$exitCode, $output] = checkSource("\$a = function_exists('array_is_list') || array_is_list(\$b);");
check('the false side of a guard is a finding', $exitCode === 1 && str_contains($output, 'function array_is_list()'), $output);

// A --polyfills file provides the polyfill for another file.
$temporary = sys_get_temp_dir() . '/php74_check_' . getmypid();
mkdir($temporary . '/out/sub', 0777, true);
file_put_contents($temporary . '/polyfills.php', "<?php\nif (!function_exists('str_starts_with')) {\n    function str_starts_with(string \$a, string \$b): bool\n    {\n        return strpos(\$a, \$b) === 0;\n    }\n}\n");
[$exitCode, $output] = checkSource('$a = str_starts_with("ab", "a");', ['--polyfills', $temporary . '/polyfills.php']);
check('a --polyfills file provides the polyfill', $exitCode === 0 && str_contains($output, 'php74-check: OK'), $output);
[$exitCode, $output] = checkSource('$a = str_starts_with("ab", "a");');
check('without --polyfills the call is a finding', $exitCode === 1, $output);

// A parse error is a finding with the file and the line.
[$exitCode, $output] = checkSource("\$a = 1;\n\$b = ;\n");
check('a parse error is reported with its line', $exitCode === 1 && str_contains($output, 'fixture.php:3: parse error (PHP 7.4 grammar)'), $output);
[$exitCode, $output] = checkSource("\$x = match (\$a) {\n    1 => 2,\n};");
check('a parse error names the PHP 8.x syntax near it', str_contains($output, 'near a match expression (PHP 8.0) on line 2'), $output);

// An attribute alone on its line is a comment for PHP 7.4.
[$exitCode, $output] = checkSource("#[\\Override]\nfunction f() {}", ['-v']);
check('an attribute alone on its line passes', $exitCode === 0 && str_contains($output, 'attribute alone on its line'), $output);
[$exitCode, $output] = checkSource("#[Foo(\n    'a',\n)]\nfunction f() {}");
check('a multi-line attribute is a finding', $exitCode === 1 && str_contains($output, 'fixture.php:2: attribute'), $output);

// A directory: *.php files and *.tpl files that start with "<?php"; other *.tpl files are skipped.
file_put_contents($temporary . '/out/Clean.php', "<?php\n\$a = 1;\n");
file_put_contents($temporary . '/out/sub/Bad.php.tpl', "<?php\n\$a?->b();\n");
file_put_contents($temporary . '/out/sub/view.twig.tpl', "{{ a?->b }}\n<?php \$a?->b();\n");
file_put_contents($temporary . '/out/notes.txt', "<?php \$a?->b();\n");
[$exitCode, $output] = runCheck([$temporary . '/out']);
check(
    'a directory checks *.php and the *.tpl files that start with <?php',
    $exitCode === 1 && str_contains($output, 'sub/Bad.php.tpl:2: nullsafe operator')
        && !str_contains($output, 'view.twig.tpl') && !str_contains($output, 'notes.txt')
        && str_contains($output, 'php74-check: FOUND 1 finding(s) in 1 file(s)'),
    $output,
);
unlink($temporary . '/out/sub/Bad.php.tpl');
[$exitCode, $output] = runCheck([$temporary . '/out']);
check('a clean directory passes with the file count', $exitCode === 0 && str_contains($output, 'php74-check: OK 1 file(s)'), $output);

// Usage errors and unreadable input exit 2.
[$exitCode, $output] = runCheck([]);
check('no argument exits 2', $exitCode === 2, $output);
[$exitCode, $output] = runCheck(['--unknown', $temporary . '/out']);
check('an unknown option exits 2', $exitCode === 2, $output);
[$exitCode, $output] = runCheck([$temporary . '/missing.php']);
check('a missing file exits 2', $exitCode === 2 && str_contains($output, 'cannot read'), $output);
[$exitCode, $output] = runCheck(['--polyfills', $temporary . '/missing.php', $temporary . '/out']);
check('a missing --polyfills file exits 2', $exitCode === 2, $output);
[$exitCode, $output] = runCheck(['--help']);
check('--help prints the usage', $exitCode === 0 && str_contains($output, 'Usage:'), $output);

foreach ([$temporary . '/out/Clean.php', $temporary . '/out/sub/view.twig.tpl', $temporary . '/out/notes.txt', $temporary . '/polyfills.php'] as $file) {
    unlink($file);
}

rmdir($temporary . '/out/sub');
rmdir($temporary . '/out');
rmdir($temporary);

echo "\n" . ($count - $failures) . '/' . $count . " passed\n";

exit($failures > 0 ? 1 : 0);

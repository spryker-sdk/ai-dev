#!/usr/bin/env php
<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

/**
 * Tells whether PHP files run on PHP 7.4. Maintainer tooling, not shipped in plugins/: it uses
 * vendor/autoload.php of this repository (nikic/php-parser 5) and runs on the PHP of the repository.
 *
 * Step 1 parses each file with the PHP 7.4 grammar of nikic/php-parser and reports each parse error.
 * Step 2 scans the syntax tree and the tokens for what that grammar accepts but PHP 7.4 rejects or
 * does not have:
 * - nullsafe ?->, match, named arguments, first-class callables f(...), throw as an expression,
 *   catch without a variable, ::class on an object, the pipe operator |>;
 * - union and intersection types, the types mixed, static, never, null, false and true;
 * - constructor property promotion, readonly properties and classes, enums, property hooks,
 *   asymmetric visibility, typed, final and dynamic class constants, constants in traits;
 * - attributes, new in initializers, new without parentheses before ->;
 * - a trailing comma in a parameter list or a closure use list (found from the token after the last
 *   parameter or use), explicit octal literals 0o, reserved keywords in namespaced names;
 * - the functions, classes and namespaces that PHP 8.0 to 8.5 added, and a few distinctive methods.
 *
 * An attribute alone on its line is a comment for PHP 7.4, so it is not a finding. A use of a new
 * function or class is not a finding when a polyfill defines it: the same file or a --polyfills file
 * defines it inside an if block whose condition calls function_exists('name'), class_exists('Name'),
 * interface_exists('Name') or enum_exists('Name'). A use is also not a finding when a runtime check
 * guards it: the use is on the true side of an if, a ternary or an && whose condition calls one of
 * these functions or method_exists() with its name, reads PHP_VERSION_ID or calls version_compare().
 *
 * After a PHP 7.4 parse error, the scan uses the syntax tree of the newest grammar, so it still lists
 * each PHP 8.x feature of the file. When the newest grammar also fails, the scan of that file can be
 * incomplete: fix the parse error and run the check again.
 *
 * Not detected:
 * - runtime changes: string to number comparison, warnings that became errors, changed signatures,
 *   new parameters of old functions, new constants;
 * - constant expressions other than new, for example enum case properties or static variable
 *   initializers with a function call;
 * - methods of new classes, except the names in PHP74_NEW_METHODS (the receiver type is not known);
 * - calls through a variable or a callable string, and polyfills that another file defines (give
 *   that file with --polyfills).
 *
 * Usage:
 *   php bin/php74-check.php [options] <file|directory>...
 *   php bin/php74-check.php --stdin [--name <label>] [options]
 *
 * Options:
 *   --polyfills <file>   A file with guarded polyfills (repeatable). Its polyfills count for each
 *                        checked file. The file itself is not checked.
 *   --stdin              Read PHP source from standard input.
 *   --name <label>       The file name in the output for --stdin (default: stdin).
 *   -v, --verbose        Also print the polyfilled and guarded uses and the attributes that PHP 7.4
 *                        reads as comments. These lines are not findings.
 *   -h, --help           Print this help.
 *
 * A directory is scanned recursively for *.php files and for *.tpl files whose content starts with
 * "<?php" (an optional "#!" line can come first). Other *.tpl files are skipped. A file given by name
 * is always checked.
 *
 * Output: one line per finding "file:line: what", then "php74-check: OK <n> file(s)" or
 * "php74-check: FOUND <n> finding(s) in <m> file(s)".
 * Exit codes: 0 no finding; 1 findings; 2 a wrong argument, an unreadable input or no file to check.
 */

declare(strict_types=1);

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PhpParser\Token;

require dirname(__DIR__) . '/vendor/autoload.php';

/** Functions that PHP 8.0 to 8.5 added, lower case => version. */
const PHP74_NEW_FUNCTIONS = [
    // 8.0
    'str_contains' => '8.0', 'str_starts_with' => '8.0', 'str_ends_with' => '8.0', 'fdiv' => '8.0',
    'get_debug_type' => '8.0', 'get_resource_id' => '8.0', 'preg_last_error_msg' => '8.0',
    'ldap_count_references' => '8.0', 'openssl_cms_encrypt' => '8.0', 'openssl_cms_decrypt' => '8.0',
    'openssl_cms_sign' => '8.0', 'openssl_cms_verify' => '8.0', 'openssl_cms_read' => '8.0',
    // 8.1
    'array_is_list' => '8.1', 'enum_exists' => '8.1', 'fsync' => '8.1', 'fdatasync' => '8.1',
    'imagecreatefromavif' => '8.1', 'imageavif' => '8.1', 'mysqli_fetch_column' => '8.1',
    'sodium_crypto_stream_xchacha20' => '8.1', 'sodium_crypto_stream_xchacha20_keygen' => '8.1',
    'sodium_crypto_stream_xchacha20_xor' => '8.1',
    // 8.2
    'ini_parse_quantity' => '8.2', 'memory_reset_peak_usage' => '8.2', 'mysqli_execute_query' => '8.2',
    'curl_upkeep' => '8.2', 'libxml_get_external_entity_loader' => '8.2',
    'openssl_cipher_key_length' => '8.2', 'sodium_crypto_stream_xchacha20_xor_ic' => '8.2',
    // 8.3
    'json_validate' => '8.3', 'mb_str_pad' => '8.3', 'str_increment' => '8.3', 'str_decrement' => '8.3',
    'stream_context_set_options' => '8.3', 'posix_sysconf' => '8.3', 'posix_pathconf' => '8.3',
    'posix_fpathconf' => '8.3', 'posix_eaccess' => '8.3', 'socket_atmark' => '8.3',
    // 8.4
    'mb_ucfirst' => '8.4', 'mb_lcfirst' => '8.4',
    'array_find' => '8.4', 'array_find_key' => '8.4', 'array_any' => '8.4', 'array_all' => '8.4',
    'mb_trim' => '8.4', 'mb_ltrim' => '8.4', 'mb_rtrim' => '8.4', 'fpow' => '8.4',
    'http_get_last_response_headers' => '8.4', 'http_clear_last_response_headers' => '8.4',
    'request_parse_body' => '8.4', 'bcdivmod' => '8.4', 'bcceil' => '8.4', 'bcfloor' => '8.4',
    'bcround' => '8.4', 'grapheme_str_split' => '8.4', 'pcntl_getqos_class' => '8.4',
    'pcntl_setqos_class' => '8.4', 'pcntl_waitid' => '8.4', 'pcntl_getcpu' => '8.4',
    // 8.5
    'array_first' => '8.5', 'array_last' => '8.5', 'get_error_handler' => '8.5',
    'get_exception_handler' => '8.5', 'curl_multi_get_handles' => '8.5', 'locale_is_right_to_left' => '8.5',
    'grapheme_levenshtein' => '8.5',
];

/** Classes, interfaces and enums that PHP 8.0 to 8.5 added, lower case without a leading \ => version. */
const PHP74_NEW_CLASSES = [
    // 8.0
    'stringable' => '8.0', 'phptoken' => '8.0', 'weakmap' => '8.0', 'valueerror' => '8.0',
    'unhandledmatcherror' => '8.0', 'attribute' => '8.0', 'internaliterator' => '8.0',
    'reflectionuniontype' => '8.0', 'reflectionattribute' => '8.0',
    // 8.1
    'unitenum' => '8.1', 'backedenum' => '8.1', 'fiber' => '8.1', 'fibererror' => '8.1',
    'reflectionenum' => '8.1', 'reflectionenumunitcase' => '8.1', 'reflectionenumbackedcase' => '8.1',
    'reflectionfiber' => '8.1', 'reflectionintersectiontype' => '8.1', 'returntypewillchange' => '8.1',
    'curlstringfile' => '8.1', 'intldatepatterngenerator' => '8.1',
    // 8.2
    'allowdynamicproperties' => '8.2', 'sensitiveparameter' => '8.2', 'sensitiveparametervalue' => '8.2',
    // 8.3
    'override' => '8.3', 'dateerror' => '8.3', 'dateobjecterror' => '8.3', 'daterangeerror' => '8.3',
    'dateexception' => '8.3', 'dateinvalidoperationexception' => '8.3',
    'dateinvalidtimezoneexception' => '8.3', 'datemalformedintervalstringexception' => '8.3',
    'datemalformedperiodstringexception' => '8.3', 'datemalformedstringexception' => '8.3',
    'sqlite3exception' => '8.3',
    // 8.4
    'deprecated' => '8.4', 'roundingmode' => '8.4', 'reflectionconstant' => '8.4',
    'streambucket' => '8.4',
    // 8.5
    'nodiscard' => '8.5', 'delayedtargetvalidation' => '8.5',
];

/** Namespaces that PHP 8.2 to 8.5 added, lower case with a trailing \ => version. */
const PHP74_NEW_NAMESPACES = [
    'random\\' => '8.2', 'dom\\' => '8.4', 'bcmath\\' => '8.4', 'pdo\\' => '8.4', 'uri\\' => '8.5',
];

/** Method names that only PHP 8.x classes have, lower case => what. The receiver type is not checked. */
const PHP74_NEW_METHODS = [
    'isenum' => 'ReflectionClass::isEnum() (PHP 8.1)',
    'ispromoted' => 'ReflectionProperty::isPromoted() (PHP 8.0)',
    'newlazyghost' => 'ReflectionClass::newLazyGhost() (PHP 8.4)',
    'newlazyproxy' => 'ReflectionClass::newLazyProxy() (PHP 8.4)',
];

/** Type names that PHP 7.4 does not have as a type, lower case => version. */
const PHP74_NEW_TYPES = [
    'mixed' => '8.0', 'static' => '8.0', 'never' => '8.1', 'null' => '8.2', 'false' => '8.2', 'true' => '8.2',
];

/** Keywords that PHP 7.4 does not allow as a part of a namespaced name. */
const PHP74_RESERVED = [
    'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const',
    'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare',
    'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'eval', 'exit', 'extends', 'final',
    'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements', 'include',
    'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list', 'namespace', 'new', 'or',
    'print', 'private', 'protected', 'public', 'require', 'require_once', 'return', 'static', 'switch',
    'throw', 'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield', '__halt_compiler',
];

final class Php74Polyfills
{
    /** @var array<string, true> lower-case function names */
    public array $functions = [];

    /** @var array<string, true> lower-case class names without a leading \ */
    public array $classes = [];

    /** @param array<\PhpParser\Node> $ast */
    public function collect(array $ast): void
    {
        $collector = new class ($this) extends NodeVisitorAbstract {
            private Php74Polyfills $polyfills;

            public function __construct(Php74Polyfills $polyfills)
            {
                $this->polyfills = $polyfills;
            }

            public function enterNode(Node $node)
            {
                if (!$node instanceof Stmt\If_) {
                    return null;
                }

                $guarded = $this->guardedNames($node->cond);

                if ($guarded === []) {
                    return null;
                }

                $finder = new \PhpParser\NodeFinder();
                $definitions = array_merge(
                    $finder->findInstanceOf($node->stmts, Stmt\Function_::class),
                    $finder->findInstanceOf($node->stmts, Stmt\ClassLike::class),
                );

                foreach ($definitions as $definition) {
                    if ($definition->name === null) {
                        continue;
                    }

                    // A function is called by its short name; a class is used by its full name.
                    $name = strtolower($definition instanceof Stmt\Function_
                        ? $definition->name->toString()
                        : ($definition->namespacedName ?? $definition->name)->toString());

                    if ($definition instanceof Stmt\Function_ && isset($guarded['function_exists'][$name])) {
                        $this->polyfills->functions[$name] = true;
                    }

                    if ($definition instanceof Stmt\ClassLike && $this->classGuarded($guarded, $name)) {
                        $this->polyfills->classes[$name] = true;
                    }
                }

                return null;
            }

            /** @return array<string, array<string, true>> guard function => guarded lower-case names */
            private function guardedNames(Expr $cond): array
            {
                $names = [];

                foreach ((new \PhpParser\NodeFinder())->findInstanceOf($cond, Expr\FuncCall::class) as $call) {
                    if (!$call->name instanceof Name || !isset($call->args[0]) || !$call->args[0] instanceof Node\Arg) {
                        continue;
                    }

                    $guard = strtolower(ltrim($call->name->toString(), '\\'));
                    $value = $call->args[0]->value;

                    if ($value instanceof Node\Scalar\String_) {
                        $names[$guard][strtolower(ltrim($value->value, '\\'))] = true;
                    }

                    if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Name) {
                        $names[$guard][strtolower(ltrim($value->class->toString(), '\\'))] = true;
                    }
                }

                return $names;
            }

            /** @param array<string, array<string, true>> $guarded */
            private function classGuarded(array $guarded, string $name): bool
            {
                foreach (['class_exists', 'interface_exists', 'enum_exists', 'trait_exists'] as $guard) {
                    if (isset($guarded[$guard][$name])) {
                        return true;
                    }
                }

                return false;
            }
        };

        (new NodeTraverser(new NameResolver(null, ['replaceNodes' => false])))->traverse($ast);
        (new NodeTraverser($collector))->traverse($ast);
    }
}

final class Php74Scanner extends NodeVisitorAbstract
{
    /** @var array<int, array{0: int, 1: string}> line, message */
    public array $findings = [];

    /** @var array<int, array{0: int, 1: string}> line, message */
    public array $notes = [];

    /** @var array<\PhpParser\Node> */
    private array $parents = [];

    /** @var array<string, true> lower-case full names of the functions that the file defines */
    private array $ownFunctions = [];

    private string $code;

    /** @var array<\PhpParser\Token> */
    private array $tokens;

    private Php74Polyfills $polyfills;

    private Node $current;

    /** @param array<\PhpParser\Token> $tokens */
    public function __construct(string $code, array $tokens, Php74Polyfills $polyfills)
    {
        $this->code = $code;
        $this->tokens = $tokens;
        $this->polyfills = $polyfills;
    }

    /** @param array<\PhpParser\Node> $nodes */
    public function beforeTraverse(array $nodes)
    {
        foreach ((new \PhpParser\NodeFinder())->findInstanceOf($nodes, Stmt\Function_::class) as $function) {
            if ($function->namespacedName !== null) {
                $this->ownFunctions[strtolower($function->namespacedName->toString())] = true;
            }
        }

        $this->scanTokens();

        return null;
    }

    public function enterNode(Node $node)
    {
        $this->check($node);
        $this->parents[] = $node;

        return null;
    }

    public function leaveNode(Node $node)
    {
        array_pop($this->parents);

        return null;
    }

    private function add(Node $node, string $message): void
    {
        $this->findings[] = [$node->getStartLine(), $message];
    }

    private function parent(): ?Node
    {
        return $this->parents === [] ? null : $this->parents[count($this->parents) - 1];
    }

    private function check(Node $node): void
    {
        $this->current = $node;

        if ($node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\NullsafePropertyFetch) {
            $this->add($node, 'nullsafe operator ?-> (PHP 8.0)');
        } elseif ($node instanceof Expr\BinaryOp\Pipe) {
            $this->add($node, 'pipe operator |> (PHP 8.5)');
        } elseif ($node instanceof Expr\Match_) {
            $this->add($node, 'match expression (PHP 8.0)');
        } elseif ($node instanceof Node\Arg && $node->name !== null) {
            $this->add($node, 'named argument ' . $node->name->toString() . ': (PHP 8.0)');
        } elseif ($node instanceof Node\VariadicPlaceholder) {
            $this->add($node, 'first-class callable syntax (...) (PHP 8.1)');
        } elseif ($node instanceof Node\UnionType) {
            $this->add($node, 'union type (PHP 8.0)');
        } elseif ($node instanceof Node\IntersectionType) {
            $this->add($node, 'intersection type (PHP 8.1)');
        } elseif ($node instanceof Node\AttributeGroup) {
            $this->checkAttribute($node);
        } elseif ($node instanceof Stmt\Enum_) {
            $this->add($node, 'enum (PHP 8.1)');
        } elseif ($node instanceof Expr\Throw_ && !$this->parent() instanceof Stmt\Expression) {
            $this->add($node, 'throw as an expression (PHP 8.0)');
        } elseif ($node instanceof Stmt\Catch_) {
            $this->checkCatch($node);
        } elseif ($node instanceof Expr\ClassConstFetch) {
            $this->checkClassConstFetch($node);
        } elseif ($node instanceof Expr\New_) {
            $this->checkNew($node);
        } elseif ($node instanceof Node\Param) {
            $this->checkParam($node);
        } elseif ($node instanceof Node\FunctionLike) {
            $this->checkFunctionLike($node);
        } elseif ($node instanceof Stmt\Property) {
            $this->checkProperty($node);
        } elseif ($node instanceof Stmt\ClassConst) {
            $this->checkClassConst($node);
        } elseif ($node instanceof Stmt\ClassLike) {
            $this->checkClassLike($node);
        } elseif ($node instanceof Expr\FuncCall) {
            $this->checkFuncCall($node);
        } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) {
            $this->checkMethodCall($node);
        } elseif ($node instanceof Expr\Instanceof_ || $node instanceof Expr\StaticPropertyFetch) {
            $this->checkClassName($node->class);
        }

        if ($node instanceof Node\FunctionLike) {
            $this->checkType($node->getReturnType());
        }

        if ($node instanceof Expr\StaticCall) {
            $this->checkClassName($node->class);
        }
    }

    private function checkAttribute(Node\AttributeGroup $group): void
    {
        $start = (int)$group->getStartFilePos();
        $end = (int)$group->getEndFilePos();
        $lineStart = strrpos(substr($this->code, 0, $start), "\n");
        $before = substr($this->code, $lineStart === false ? 0 : $lineStart + 1, $start - ($lineStart === false ? 0 : $lineStart + 1));
        $lineEnd = strpos($this->code, "\n", $end);
        $after = substr($this->code, $end + 1, $lineEnd === false ? null : $lineEnd - $end - 1);
        $alone = $group->getStartLine() === $group->getEndLine()
            && trim($before) === ''
            && preg_match('~^\s*(?:(?://|#).*)?$~', $after) === 1;

        if ($alone) {
            $this->notes[] = [$group->getStartLine(), 'attribute alone on its line: a comment for PHP 7.4'];

            return;
        }

        $this->add($group, 'attribute #[...] that is not alone on its line: PHP 7.4 reads the rest of the line as a comment (PHP 8.0)');
    }

    private function checkCatch(Stmt\Catch_ $catch): void
    {
        if ($catch->var === null) {
            $this->add($catch, 'catch without a variable (PHP 8.0)');
        }

        foreach ($catch->types as $type) {
            $this->checkClassName($type);
        }
    }

    private function checkClassConstFetch(Expr\ClassConstFetch $fetch): void
    {
        if ($fetch->name instanceof Expr) {
            $this->add($fetch, 'dynamic class constant fetch ::{...} (PHP 8.3)');

            return;
        }

        $isClass = strtolower($fetch->name->toString()) === 'class';

        if ($isClass && !$fetch->class instanceof Name) {
            $this->add($fetch, '::class on an object (PHP 8.0)');
        }

        if (!$isClass) {
            $this->checkClassName($fetch->class);
        }
    }

    private function checkNew(Expr\New_ $new): void
    {
        $this->checkClassName($new->class);

        $parent = $this->parent();
        $member = $parent instanceof Expr\MethodCall || $parent instanceof Expr\PropertyFetch
            || $parent instanceof Expr\NullsafeMethodCall || $parent instanceof Expr\NullsafePropertyFetch
            || $parent instanceof Expr\ArrayDimFetch;

        if ($member && $parent->var === $new && $this->nextToken((int)$new->getEndTokenPos()) !== ')') {
            $this->add($new, 'new without parentheses before a member access (PHP 8.4)');
        }

        for ($index = count($this->parents) - 1; $index >= 0; $index--) {
            $ancestor = $this->parents[$index];

            if ($ancestor instanceof Node\Param || $ancestor instanceof Node\Const_
                || $ancestor instanceof Node\StaticVar || $ancestor instanceof Node\PropertyItem
            ) {
                $this->add($new, 'new in an initializer (PHP 8.1)');

                return;
            }

            if ($ancestor instanceof Stmt || $ancestor instanceof Node\FunctionLike || $ancestor instanceof Node\Attribute) {
                return;
            }
        }
    }

    private function checkParam(Node\Param $param): void
    {
        if (($param->flags & Modifiers::READONLY) !== 0) {
            $this->add($param, 'readonly promoted property (PHP 8.1)');
        } elseif ($param->flags !== 0) {
            $this->add($param, 'constructor property promotion (PHP 8.0)');
        }

        if ($param->hooks !== []) {
            $this->add($param, 'property hooks (PHP 8.4)');
        }

        $this->checkType($param->type);
    }

    private function checkFunctionLike(Node\FunctionLike $function): void
    {
        $params = $function->getParams();

        if ($params !== [] && $this->nextToken((int)$params[count($params) - 1]->getEndTokenPos()) === ',') {
            $this->add($function, 'trailing comma in a parameter list (PHP 8.0)');
        }

        if ($function instanceof Expr\Closure && $function->uses !== []
            && $this->nextToken((int)$function->uses[count($function->uses) - 1]->getEndTokenPos()) === ','
        ) {
            $this->add($function, 'trailing comma in a closure use list (PHP 8.0)');
        }
    }

    private function checkProperty(Stmt\Property $property): void
    {
        if (($property->flags & Modifiers::READONLY) !== 0) {
            $this->add($property, 'readonly property (PHP 8.1)');
        }

        if (($property->flags & Modifiers::VISIBILITY_SET_MASK) !== 0) {
            $this->add($property, 'asymmetric visibility (PHP 8.4)');
        }

        if ($property->hooks !== []) {
            $this->add($property, 'property hooks (PHP 8.4)');
        }

        $this->checkType($property->type);
    }

    private function checkClassConst(Stmt\ClassConst $const): void
    {
        if ($const->type !== null) {
            $this->add($const, 'typed class constant (PHP 8.3)');
        }

        if (($const->flags & Modifiers::FINAL) !== 0) {
            $this->add($const, 'final class constant (PHP 8.1)');
        }

        if ($this->parent() instanceof Stmt\Trait_) {
            $this->add($const, 'constant in a trait (PHP 8.2)');
        }
    }

    private function checkClassLike(Stmt\ClassLike $class): void
    {
        if ($class instanceof Stmt\Class_ && ($class->flags & Modifiers::READONLY) !== 0) {
            $this->add($class, 'readonly class (PHP 8.2)');
        }

        $parents = [];

        if ($class instanceof Stmt\Class_) {
            $parents = array_merge($class->extends !== null ? [$class->extends] : [], $class->implements);
        } elseif ($class instanceof Stmt\Interface_) {
            $parents = $class->extends;
        }

        foreach ($parents as $name) {
            $this->checkClassName($name);
        }
    }

    private function checkFuncCall(Expr\FuncCall $call): void
    {
        if (!$call->name instanceof Name || $call->name->isQualified()) {
            return;
        }

        $name = strtolower($call->name->getLast());
        $namespaced = $call->name->getAttribute('namespacedName');

        if (!isset(PHP74_NEW_FUNCTIONS[$name])
            || ($namespaced instanceof Name && isset($this->ownFunctions[strtolower($namespaced->toString())]))
        ) {
            return;
        }

        $what = 'function ' . $name . '() (PHP ' . PHP74_NEW_FUNCTIONS[$name] . ')';
        $this->addApi($call, 'function_exists', $name, $what, isset($this->polyfills->functions[$name]));
    }

    /** @param \PhpParser\Node\Expr\MethodCall|\PhpParser\Node\Expr\StaticCall $call */
    private function checkMethodCall(Expr $call): void
    {
        if ($call->name instanceof Node\Identifier && isset(PHP74_NEW_METHODS[$call->name->toLowerString()])) {
            $what = 'method ' . PHP74_NEW_METHODS[$call->name->toLowerString()] . ', if the receiver is that class';
            $this->addApi($call, 'method_exists', $call->name->toLowerString(), $what, false);
        }
    }

    /**
     * The union or intersection type itself is a finding of check(). Inside it, the type names are
     * checked only for new classes.
     */
    private function checkType(?Node $type, bool $inComplexType = false): void
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $member) {
                $this->checkType($member, true);
            }

            return;
        }

        if (($type instanceof Node\Identifier || ($type instanceof Name && $type->isUnqualified()))
            && isset(PHP74_NEW_TYPES[$type->toLowerString()])
        ) {
            if ($inComplexType) {
                return;
            }

            $this->add($type, 'type ' . $type->toLowerString() . ' (PHP ' . PHP74_NEW_TYPES[$type->toLowerString()] . ')');

            return;
        }

        if ($type instanceof Name) {
            $this->checkClassName($type);
        }
    }

    /** @param \PhpParser\Node|string|null $class */
    private function checkClassName($class): void
    {
        if (!$class instanceof Name || $class->isSpecialClassName() || isset(PHP74_NEW_TYPES[$class->toLowerString()])) {
            return;
        }

        $resolved = $class->getAttribute('resolvedName');
        $name = strtolower(ltrim(($resolved instanceof Name ? $resolved : $class)->toString(), '\\'));
        $version = PHP74_NEW_CLASSES[$name] ?? null;

        foreach (PHP74_NEW_NAMESPACES as $prefix => $namespaceVersion) {
            if (strpos($name, $prefix) === 0) {
                $version = $namespaceVersion;
            }
        }

        if ($version === null) {
            return;
        }

        $what = 'class ' . ($resolved instanceof Name ? $resolved->toString() : $class->toString()) . ' (PHP ' . $version . ')';
        $this->addApi($class, 'class_exists', $name, $what, isset($this->polyfills->classes[$name]));
    }

    /**
     * A function, class or method of PHP 8.x is a finding unless a polyfill defines it, or a runtime
     * check guards the use: the use is on the true side of an if, a ternary or an && whose condition
     * calls function_exists()/class_exists()/interface_exists()/enum_exists()/method_exists() with its
     * name, or reads PHP_VERSION_ID or calls version_compare().
     */
    private function addApi(Node $node, string $guard, string $name, string $what, bool $polyfilled): void
    {
        if ($polyfilled) {
            $this->notes[] = [$node->getStartLine(), 'polyfilled: ' . $what];

            return;
        }

        if ($this->guarded($guard, $name)) {
            $this->notes[] = [$node->getStartLine(), 'guarded by a runtime check: ' . $what];

            return;
        }

        $this->add($node, $what);
    }

    private function guarded(string $guard, string $name): bool
    {
        $path = array_merge($this->parents, [$this->current]);

        for ($index = count($path) - 2; $index >= 0; $index--) {
            $ancestor = $path[$index];
            $child = $path[$index + 1];
            $condition = null;

            if (($ancestor instanceof Expr\BinaryOp\BooleanAnd || $ancestor instanceof Expr\BinaryOp\LogicalAnd) && $child === $ancestor->right) {
                $condition = $ancestor->left;
            } elseif ($ancestor instanceof Expr\Ternary && $ancestor->if !== null && $child === $ancestor->if) {
                $condition = $ancestor->cond;
            } elseif (($ancestor instanceof Stmt\If_ || $ancestor instanceof Stmt\ElseIf_) && in_array($child, $ancestor->stmts, true)) {
                $condition = $ancestor->cond;
            }

            if ($condition !== null && $this->guardIn($condition, $guard, $name)) {
                return true;
            }
        }

        return false;
    }

    private function guardIn(Expr $condition, string $guard, string $name): bool
    {
        $finder = new \PhpParser\NodeFinder();

        foreach ($finder->findInstanceOf($condition, Expr\ConstFetch::class) as $const) {
            if (strtoupper($const->name->toString()) === 'PHP_VERSION_ID') {
                return true;
            }
        }

        $guards = $guard === 'class_exists' ? ['class_exists', 'interface_exists', 'enum_exists', 'trait_exists'] : [$guard];

        foreach ($finder->findInstanceOf($condition, Expr\FuncCall::class) as $call) {
            if (!$call->name instanceof Name) {
                continue;
            }

            $function = strtolower(ltrim($call->name->toString(), '\\'));

            if ($function === 'version_compare') {
                return true;
            }

            $argument = $call->args[$guard === 'method_exists' ? 1 : 0] ?? null;

            if (in_array($function, $guards, true) && $argument instanceof Node\Arg
                && strtolower(ltrim($this->literal($argument->value), '\\')) === $name
            ) {
                return true;
            }
        }

        return false;
    }

    private function literal(Expr $value): string
    {
        if ($value instanceof Node\Scalar\String_) {
            return $value->value;
        }

        if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Name) {
            $resolved = $value->class->getAttribute('resolvedName');

            return ($resolved instanceof Name ? $resolved : $value->class)->toString();
        }

        return '';
    }

    private function nextToken(int $position): ?string
    {
        for ($index = $position + 1; $index < count($this->tokens); $index++) {
            $token = $this->tokens[$index];

            if (!$token->isIgnorable()) {
                return $token->text;
            }
        }

        return null;
    }

    private function scanTokens(): void
    {
        foreach ($this->tokens as $token) {
            if ($token->id === T_LNUMBER && preg_match('~^0[oO]~', $token->text) === 1) {
                $this->findings[] = [$token->line, 'explicit octal literal ' . $token->text . ' (PHP 8.1)'];
            }

            if ($token->id !== T_NAME_QUALIFIED && $token->id !== T_NAME_FULLY_QUALIFIED && $token->id !== T_NAME_RELATIVE) {
                continue;
            }

            $parts = explode('\\', ltrim($token->text, '\\'));

            if ($token->id === T_NAME_RELATIVE) {
                array_shift($parts);
            }

            foreach ($parts as $part) {
                if (in_array(strtolower($part), PHP74_RESERVED, true)) {
                    $this->findings[] = [$token->line, 'reserved keyword "' . $part . '" in the name ' . $token->text . ' (PHP 8.0)'];

                    break;
                }
            }
        }
    }
}

final class Php74Check
{
    private Parser $parser;

    private Parser $newestParser;

    private Php74Polyfills $polyfills;

    private bool $verbose;

    public int $findings = 0;

    public int $filesWithFindings = 0;

    public int $files = 0;

    public function __construct(Php74Polyfills $polyfills, bool $verbose)
    {
        $this->parser = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(7, 4));
        $this->newestParser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->polyfills = $polyfills;
        $this->verbose = $verbose;
    }

    /**
     * After a PHP 7.4 parse error, the PHP 7.4 parser gives a part of the syntax tree or none. Then the
     * scan uses the syntax tree of the newest grammar, if that grammar parses the file without an error.
     *
     * @return array{0: array<\PhpParser\Node>, 1: array<\PhpParser\Token>, 2: array<\PhpParser\Error>}
     */
    public function parse(string $code): array
    {
        $errors = new Collecting();
        $ast = $this->parser->parse($code, $errors) ?? [];
        $tokens = $this->parser->getTokens();

        if ($errors->hasErrors()) {
            $newestErrors = new Collecting();
            $newestAst = $this->newestParser->parse($code, $newestErrors);

            if ($newestAst !== null && !$newestErrors->hasErrors()) {
                return [$newestAst, $this->newestParser->getTokens(), $errors->getErrors()];
            }
        }

        return [$ast, $tokens, $errors->getErrors()];
    }

    /**
     * PHP 7.4 has no match, enum, readonly and |> tokens, so the parse error names another token. The
     * hint names the PHP 8.x syntax on the error line or the 3 lines before it.
     *
     * @param array<\PhpParser\Token> $tokens
     */
    private function hint(array $tokens, int $line): string
    {
        $significant = array_values(array_filter($tokens, static function (Token $token): bool {
            return !$token->isIgnorable();
        }));

        $candidates = [];

        foreach ($significant as $index => $token) {
            if ($token->line >= $line - 3 && $token->line <= $line) {
                $candidates[] = $index;
            }
        }

        // The error line first, then the lines before it.
        usort($candidates, static function (int $left, int $right) use ($significant): int {
            return [$significant[$right]->line, $left] <=> [$significant[$left]->line, $right];
        });

        foreach ($candidates as $index) {
            $token = $significant[$index];

            $next = $significant[$index + 1] ?? null;
            $word = $token->id === T_STRING || $token->id === T_MATCH || $token->id === T_ENUM || $token->id === T_READONLY
                ? strtolower($token->text)
                : '';

            if ($word === 'match' && $next !== null && $next->text === '(') {
                return '; near a match expression (PHP 8.0) on line ' . $token->line;
            }

            if ($word === 'enum' && $next !== null && $next->id === T_STRING) {
                return '; near an enum (PHP 8.1) on line ' . $token->line;
            }

            if ($word === 'readonly') {
                return '; near readonly (PHP 8.1) on line ' . $token->line;
            }

            if ($token->text === '|>' || ($token->text === '|' && $next !== null && $next->text === '>' && $next->pos === $token->pos + 1)) {
                return '; near the pipe operator |> (PHP 8.5) on line ' . $token->line;
            }
        }

        return '';
    }

    public function check(string $label, string $code): void
    {
        $this->files++;
        [$ast, $tokens, $errors] = $this->parse($code);
        $findings = [];

        foreach ($errors as $error) {
            $findings[] = [$error->getStartLine(), 'parse error (PHP 7.4 grammar): ' . $error->getRawMessage()
                . $this->hint($tokens, $error->getStartLine())];
        }


        $polyfills = clone $this->polyfills;
        $polyfills->collect($ast);
        $scanner = new Php74Scanner($code, $tokens, $polyfills);
        (new NodeTraverser($scanner))->traverse($ast);
        $findings = array_merge($findings, $scanner->findings);
        $notes = $this->verbose ? $scanner->notes : [];

        $lines = [];

        foreach ($findings as [$line, $message]) {
            $lines[] = [$line, 0, $label . ':' . $line . ': ' . $message];
        }

        foreach ($notes as [$line, $message]) {
            $lines[] = [$line, 1, $label . ':' . $line . ': ' . $message];
        }

        usort($lines, static function (array $left, array $right): int {
            return [$left[0], $left[1]] <=> [$right[0], $right[1]];
        });

        foreach (array_unique(array_column($lines, 2)) as $line) {
            echo $line . "\n";
        }

        $this->findings += count(array_unique(array_column(array_filter($lines, static function (array $line): bool {
            return $line[1] === 0;
        }), 2)));
        $this->filesWithFindings += $findings === [] ? 0 : 1;
    }
}

function php74_usage(string $message): void
{
    fwrite(STDERR, 'php74-check: ' . $message . "\nUsage: php bin/php74-check.php [--polyfills <file>]... [-v] <file|directory>...\n"
        . "       php bin/php74-check.php --stdin [--name <label>] [--polyfills <file>]... [-v]\n"
        . "Run with --help for the details.\n");

    exit(2);
}

/** @return array<string> the files to check in a directory, sorted */
function php74_directory_files(string $directory): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $path = $file->getPathname();

        if (!$file->isFile()) {
            continue;
        }

        if (substr($path, -4) === '.php') {
            $files[] = $path;
        } elseif (substr($path, -4) === '.tpl') {
            $head = (string)@file_get_contents($path, false, null, 0, 4096);

            if (preg_match('~^(?:#![^\n]*\n)?<\?php~', $head) === 1) {
                $files[] = $path;
            }
        }
    }

    sort($files);

    return $files;
}

$arguments = array_slice($argv, 1);
$paths = [];
$polyfillFiles = [];
$useStdin = false;
$stdinName = 'stdin';
$verbose = false;

for ($index = 0; $index < count($arguments); $index++) {
    $argument = $arguments[$index];

    if ($argument === '-h' || $argument === '--help') {
        $source = (string)file_get_contents(__FILE__);
        preg_match('~/\*\*\n \* Tells.*?\*/~s', $source, $match);
        echo preg_replace('~^ \* ?~m', '', substr($match[0], 4, -3)) . "\n";

        exit(0);
    }

    if ($argument === '-v' || $argument === '--verbose') {
        $verbose = true;
    } elseif ($argument === '--stdin') {
        $useStdin = true;
    } elseif ($argument === '--polyfills' || $argument === '--name') {
        if (!isset($arguments[$index + 1]) || $arguments[$index + 1] === '') {
            php74_usage($argument . ' needs a value');
        }

        $index++;

        if ($argument === '--polyfills') {
            $polyfillFiles[] = $arguments[$index];
        } else {
            $stdinName = $arguments[$index];
        }
    } elseif (strpos($argument, '--polyfills=') === 0) {
        $polyfillFiles[] = substr($argument, strlen('--polyfills='));
    } elseif (strpos($argument, '--name=') === 0) {
        $stdinName = substr($argument, strlen('--name='));
    } elseif ($argument !== '' && $argument[0] === '-') {
        php74_usage('unknown option ' . $argument);
    } else {
        $paths[] = $argument;
    }
}

if ($paths === [] && !$useStdin) {
    php74_usage('no file, directory or --stdin given');
}

$exitCode = 0;
$polyfills = new Php74Polyfills();
$checker = new Php74Check($polyfills, $verbose);

foreach ($polyfillFiles as $polyfillFile) {
    $code = is_file($polyfillFile) ? @file_get_contents($polyfillFile) : false;

    if ($code === false) {
        php74_usage('cannot read the polyfills file ' . $polyfillFile);
    }

    $polyfills->collect($checker->parse($code)[0]);
}

$inputs = [];

foreach ($paths as $path) {
    if (is_dir($path)) {
        $inputs = array_merge($inputs, php74_directory_files(rtrim($path, '/')));
    } elseif (is_file($path)) {
        $inputs[] = $path;
    } else {
        fwrite(STDERR, 'php74-check: cannot read ' . $path . "\n");
        $exitCode = 2;
    }
}

if ($useStdin) {
    $checker->check($stdinName, (string)stream_get_contents(STDIN));
}

foreach ($inputs as $input) {
    $code = @file_get_contents($input);

    if ($code === false) {
        fwrite(STDERR, 'php74-check: cannot read ' . $input . "\n");
        $exitCode = 2;

        continue;
    }

    $checker->check($input, $code);
}

if ($checker->files === 0) {
    fwrite(STDERR, "php74-check: no PHP file to check\n");

    exit(2);
}

if ($checker->findings > 0) {
    echo 'php74-check: FOUND ' . $checker->findings . ' finding(s) in ' . $checker->filesWithFindings . " file(s)\n";
} else {
    echo 'php74-check: OK ' . $checker->files . " file(s)\n";
}

exit($exitCode !== 0 ? $exitCode : ($checker->findings > 0 ? 1 : 0));

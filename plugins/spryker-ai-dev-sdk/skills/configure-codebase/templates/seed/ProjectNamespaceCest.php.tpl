<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}Test\Shared\Example\Example;

use {{NS}}Test\Shared\Example\ExampleTester;

/**
 * Asserts what the suite cannot fake: the Composer autoload wiring of the {{NS}} namespace.
 *
 * Once the project has a real override, add a precedence test here, for example:
 * (new \Spryker\Zed\Kernel\ClassResolver\Config\BundleConfigResolver())
 *     ->resolve(\{{SHIPPED}}\Zed\<Module>\<Module>Config::class)
 * must be an instance of \{{NS}}\Zed\<Module>\<Module>Config, the override must extend the {{SHIPPED}}
 * class (not core), and its payload must hold the project values.
 *
 * @group {{NS}}Test
 * @group Shared
 * @group Example
 * @group Example
 * @group ProjectNamespaceCest
 */
class ProjectNamespaceCest
{
    /**
     * @param \{{NS}}Test\Shared\Example\ExampleTester $i
     *
     * @return void
     */
    public function testComposerAutoloadsTheProjectNamespace(ExampleTester $i): void
    {
        $composer = json_decode((string)file_get_contents(APPLICATION_ROOT_DIR . '/composer.json'), true);

        $i->assertSame('src/{{NS}}/', $composer['autoload']['psr-4']['{{NS}}\\'] ?? null);
        $i->assertSame('tests/{{NS}}Test/', $composer['autoload-dev']['psr-4']['{{NS}}Test\\'] ?? null);
    }
}

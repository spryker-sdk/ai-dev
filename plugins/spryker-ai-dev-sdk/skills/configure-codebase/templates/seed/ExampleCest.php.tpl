<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}Test\Shared\Example\Example;

use {{NS}}Test\Shared\Example\ExampleTester;

/**
 * Smoke test: the test infrastructure of the {{NS}} namespace is wired and runs.
 * ProjectNamespaceCest holds the assertions that can fail.
 *
 * @group {{NS}}Test
 * @group Shared
 * @group Example
 * @group Example
 * @group ExampleCest
 */
class ExampleCest
{
    /**
     * @param \{{NS}}Test\Shared\Example\ExampleTester $i
     *
     * @return void
     */
    public function testCustomNamespaceTestInfrastructureIsRunnable(ExampleTester $i): void
    {
        $i->assertTrue(true);
    }
}

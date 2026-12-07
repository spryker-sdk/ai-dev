<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{TEST_ROOT_NS}}\Helper;

use Codeception\Module;
use Generated\Shared\DataBuilder\{{ENTITY}}Builder;
use Generated\Shared\Transfer\{{ENTITY}}Transfer;
use SprykerTest\Shared\Testify\Helper\LocatorHelperTrait;

class {{MODULE}}Helper extends Module
{
    use LocatorHelperTrait;

    /**
     * @param array<string, mixed> $seed
     */
    public function have{{ENTITY}}(array $seed = []): {{ENTITY}}Transfer
    {
        return $this->getLocator()->{{LOCATOR}}()->facade()
            ->create{{ENTITY}}((new {{ENTITY}}Builder($seed))->build());
    }
}

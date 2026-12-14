<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{TEST_ROOT_NS}};

use Codeception\Actor;

/**
 * @method void wantTo($text)
 * @method void execute($callable)
{{TESTER_METHODS}}
 * @SuppressWarnings(PHPMD)
 */
class {{TESTER}} extends Actor
{
    use _generated\{{TESTER}}Actions;
}

<?php

namespace PyzTest\Zed\Gizmo\Business;

use Codeception\Test\Unit;
use Example\Zed\Gizmo\Business\GizmoFacade;

/**
 * A partial mock of the facade replaces format(): neither GizmoFacade::format() nor Formatter::format() is tested.
 */
class PartialMockReplacedTest extends Unit
{
    public function testFormat(): void
    {
        $facade = $this->createPartialMock(GizmoFacade::class, ['format']);
        $facade->format(1);
    }
}

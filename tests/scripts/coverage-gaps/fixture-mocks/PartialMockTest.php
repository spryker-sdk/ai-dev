<?php

namespace PyzTest\Zed\Gizmo\Business;

use Codeception\Test\Unit;
use Example\Zed\Gizmo\Business\GizmoFacade;

/**
 * A partial mock of the facade replaces calculate() only: GizmoFacade::format() and Formatter::format() are tested.
 */
class PartialMockTest extends Unit
{
    public function testFormat(): void
    {
        $facade = $this->createPartialMock(GizmoFacade::class, ['calculate']);
        $facade->format(1);
    }
}

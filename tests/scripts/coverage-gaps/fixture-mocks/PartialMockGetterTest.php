<?php

namespace PyzTest\Zed\Gizmo\Business;

use Codeception\Test\Unit;
use Example\Zed\Gizmo\Business\GizmoBusinessFactory;
use Example\Zed\Gizmo\Business\GizmoFacade;

/**
 * A partial mock of the facade replaces getFactory(): GizmoFacade::format() is tested, Formatter is not.
 */
class PartialMockGetterTest extends Unit
{
    public function testFormat(): void
    {
        $facade = $this->getMockBuilder(GizmoFacade::class)
            ->onlyMethods(['getFactory'])
            ->getMock();
        $facade->method('getFactory')->willReturn($this->createMock(GizmoBusinessFactory::class));
        $facade->format(1);
    }
}

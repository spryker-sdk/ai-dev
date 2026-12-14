<?php

namespace PyzTest\Zed\Gizmo\Business;

use Codeception\Test\Unit;
use Example\Zed\Gizmo\Business\GizmoBusinessFactory;
use Example\Zed\Gizmo\Business\GizmoFacade;

/**
 * A facade built in the test with the real factory: GizmoFacade::format() and Formatter::format() are tested.
 */
class SetFactoryRealTest extends Unit
{
    public function testFormat(): void
    {
        $factory = new GizmoBusinessFactory();
        $facade = new GizmoFacade();
        $facade->setFactory($factory);
        $facade->format(1);
    }
}

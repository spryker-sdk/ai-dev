<?php

namespace CheckedTest\Zed\Checked\Business;

use Checked\Zed\Checked\Business\Model\NoisyStep;

// CycleATest and CycleBTest extend each other: the parent chain is a cycle.
class CycleATest extends CycleBTest
{
    public function testExecute(): void
    {
        (new NoisyStep())->execute();
    }
}

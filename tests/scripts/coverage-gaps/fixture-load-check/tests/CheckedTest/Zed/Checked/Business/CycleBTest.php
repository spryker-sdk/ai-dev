<?php

namespace CheckedTest\Zed\Checked\Business;

// CycleATest and CycleBTest extend each other: the parent chain is a cycle.
class CycleBTest extends CycleATest
{
    public function testNothing(): void
    {
    }
}

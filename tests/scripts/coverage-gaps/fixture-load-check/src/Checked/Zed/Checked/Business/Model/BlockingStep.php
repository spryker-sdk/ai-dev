<?php

namespace Checked\Zed\Checked\Business\Model;

// Code at the top level that blocks: the load check stops it after COVERAGE_GAPS_LOAD_TIMEOUT seconds.
sleep(30);

class BlockingStep
{
    public function execute(): void
    {
    }
}

<?php

namespace Checked\Zed\Checked\Business\Model;

// Writes more than a pipe buffer to stderr, only in the load-check child process. Loads without error.
if (getenv('COVERAGE_GAPS_LOAD_CHECK') === '1') {
    fwrite(STDERR, str_repeat('x', 1024 * 1024));
}

class NoisyStep
{
    public function execute(): void
    {
    }
}

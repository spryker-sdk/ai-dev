<?php

namespace Pyz\Zed\Bar\Business;

use Spryker\Shared\Log\LoggerTrait;

class BarImporter
{
    use LoggerTrait;

    public function import(array $rows): int
    {
        $this->getLogger()->warning('Bar import skipped empty rows', ['count' => count($rows)]);
        $this->getLogger()->info('[AI-DEBUG] BarImporter rows', ['rows' => $rows]);

        return count($rows);
    }
}

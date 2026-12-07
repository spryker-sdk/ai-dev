<?php

namespace Pyz\Zed\Bar\Business;

use Spryker\Shared\Log\LoggerTrait;

class BarImporter
{
    use LoggerTrait;

    public function import(array $rows): int
    {
        $this->getLogger()->warning('Bar import skipped empty rows', ['count' => count($rows)]);

        return count($rows);
    }
}

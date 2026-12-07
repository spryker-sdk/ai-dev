<?php

namespace Pyz\Zed\Baz\Business;

use Spryker\Shared\Log\LoggerTrait;

class BazReader
{
    use LoggerTrait;

    public function read(int $id): array
    {
        $this->getLogger()
            ->info('[AI-DEBUG] BazReader::read', ['id' => $id]);

        return [];
    }
}

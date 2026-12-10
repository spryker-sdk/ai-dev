<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Business\DataImport\{{ENTITY}}DataImportStep;

use {{NS}}\Zed\{{MODULE}}\Business\DataSet\{{ENTITY}}DataSetInterface;
use {{REF_QUERY_FQCN}};
use {{REF_MAP_FQCN}};
use Spryker\Zed\DataImport\Business\Exception\EntityNotFoundException;
use Spryker\Zed\DataImport\Business\Model\DataImportStep\DataImportStepInterface;
use Spryker\Zed\DataImport\Business\Model\DataSet\DataSetInterface;

class {{STEP}} implements DataImportStepInterface
{
    /**
     * @var array<string, int>
     */
    protected array $idCache = [];

    public function execute(DataSetInterface $dataSet): void
    {
        $value = trim((string)($dataSet[{{ENTITY}}DataSetInterface::{{LOOKUP_CONST}}] ?? ''));
        if ($value === '') {
            $dataSet[{{ENTITY}}DataSetInterface::{{FK_CONST}}] = null;

            return;
        }

        if (!isset($this->idCache[$value])) {
            $id = {{REF_QUERY}}::create()
                ->filterBy{{LOOKUP_PHPNAME}}($value)
                ->select([{{REF_MAP}}::{{REF_ID_COL}}])
                ->findOne();

            if ($id === null) {
                throw new EntityNotFoundException(sprintf('No {{REF_TABLE}} row with {{LOOKUP_COLUMN}} "%s".', $value));
            }

            $this->idCache[$value] = (int)$id;
        }

        $dataSet[{{ENTITY}}DataSetInterface::{{FK_CONST}}] = $this->idCache[$value];
    }
}

<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Business\DataImport\{{ENTITY}}DataImportStep;

use {{NS}}\Zed\{{MODULE}}\Business\DataSet\{{ENTITY}}DataSetInterface;
use {{QUERY_FQCN}};
use Spryker\Zed\DataImport\Business\Model\DataImportStep\DataImportStepInterface;
use Spryker\Zed\DataImport\Business\Model\DataSet\DataSetInterface;

class {{ENTITY}}WriterStep implements DataImportStepInterface
{
    public function execute(DataSetInterface $dataSet): void
    {
        $entity = {{QUERY}}::create()
            ->filterBy{{KEY_PHPNAME}}({{KEY_VALUE}})
            ->findOneOrCreate();

        $entity
{{SETTERS}};

        if ($entity->isNew() || $entity->isModified()) {
            $entity->save();
        }
    }
{{HELPERS}}}

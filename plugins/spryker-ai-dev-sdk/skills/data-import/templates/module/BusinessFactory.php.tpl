<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Business;

use Generated\Shared\Transfer\DataImporterConfigurationTransfer;
{{STEP_USES}}use Spryker\Zed\DataImport\Business\DataImportBusinessFactory;
use Spryker\Zed\DataImport\Business\Model\DataImporterInterface;
use Spryker\Zed\DataImport\Business\Model\DataImportStep\DataImportStepInterface;

/**
 * @method \{{NS}}\Zed\{{MODULE}}\{{MODULE}}Config getConfig()
 */
class {{MODULE}}BusinessFactory extends DataImportBusinessFactory
{
    public function get{{ENTITY}}DataImport(
        ?DataImporterConfigurationTransfer $dataImporterConfigurationTransfer = null,
    ): DataImporterInterface {
        /** @var \Spryker\Zed\DataImport\Business\Model\DataImporter $dataImporter */
        $dataImporter = $this->getCsvDataImporterFromConfig(
            $dataImporterConfigurationTransfer ?: $this->getConfig()->get{{ENTITY}}DataImporterConfiguration(),
        );

        $dataSetStepBroker = $this->createTransactionAwareDataSetStepBroker();
        $dataSetStepBroker
{{STEP_ADDS}};

        $dataImporter->addDataSetStepBroker($dataSetStepBroker);

        return $dataImporter;
    }
{{STEP_METHODS}}}

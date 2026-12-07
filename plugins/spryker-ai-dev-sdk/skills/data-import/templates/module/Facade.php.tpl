<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Business;

use Generated\Shared\Transfer\DataImporterConfigurationTransfer;
use Generated\Shared\Transfer\DataImporterReportTransfer;
use Spryker\Zed\Kernel\Business\AbstractFacade;

/**
 * @method \{{NS}}\Zed\{{MODULE}}\Business\{{MODULE}}BusinessFactory getFactory()
 */
class {{MODULE}}Facade extends AbstractFacade implements {{MODULE}}FacadeInterface
{
    /**
     * {@inheritDoc}
     *
     * @api
     */
    public function import{{PLURAL}}(
        ?DataImporterConfigurationTransfer $dataImporterConfigurationTransfer = null,
    ): DataImporterReportTransfer {
        return $this->getFactory()
            ->get{{ENTITY}}DataImport($dataImporterConfigurationTransfer)
            ->import($dataImporterConfigurationTransfer);
    }
}

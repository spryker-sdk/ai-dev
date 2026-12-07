<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Communication\Plugin;

use Generated\Shared\Transfer\DataImporterConfigurationTransfer;
use Generated\Shared\Transfer\DataImporterReportTransfer;
use {{NS}}\Zed\{{MODULE}}\{{MODULE}}Config;
use Spryker\Zed\DataImport\Dependency\Plugin\DataImportPluginInterface;
use Spryker\Zed\Kernel\Communication\AbstractPlugin;

/**
 * @method \{{NS}}\Zed\{{MODULE}}\Business\{{MODULE}}FacadeInterface getFacade()
 * @method \{{NS}}\Zed\{{MODULE}}\{{MODULE}}Config getConfig()
 */
class {{ENTITY}}DataImportPlugin extends AbstractPlugin implements DataImportPluginInterface
{
    /**
     * {@inheritDoc}
     *
     * @api
     */
    public function import(
        ?DataImporterConfigurationTransfer $dataImporterConfigurationTransfer = null,
    ): DataImporterReportTransfer {
        return $this->getFacade()->import{{PLURAL}}($dataImporterConfigurationTransfer);
    }

    /**
     * {@inheritDoc}
     *
     * @api
     */
    public function getImportType(): string
    {
        return {{MODULE}}Config::IMPORT_TYPE_{{ENTITY_UPPER}};
    }
}

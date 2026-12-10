<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Business;

use Generated\Shared\Transfer\DataImporterConfigurationTransfer;
use Generated\Shared\Transfer\DataImporterReportTransfer;

interface {{MODULE}}FacadeInterface
{
    /**
     * Specification:
     * - Imports {{TYPE}} rows from the configured CSV file into {{TABLE}}.
     *
     * @api
     */
    public function import{{PLURAL}}(
        ?DataImporterConfigurationTransfer $dataImporterConfigurationTransfer = null,
    ): DataImporterReportTransfer;
}

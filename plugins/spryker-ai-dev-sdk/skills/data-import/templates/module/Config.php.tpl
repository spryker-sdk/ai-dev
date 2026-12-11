<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}};

use Generated\Shared\Transfer\DataImporterConfigurationTransfer;
use Spryker\Zed\DataImport\DataImportConfig;

class {{MODULE}}Config extends DataImportConfig
{
    {{CONST_STRING_DOC}}public const {{CONST_STRING}}IMPORT_TYPE_{{ENTITY_UPPER}} = '{{TYPE}}';

    /**
     * @api
     */
    public function get{{ENTITY}}DataImporterConfiguration(): DataImporterConfigurationTransfer
    {
        return $this->buildImporterConfiguration(
            $this->getDataImportRootPath() . '{{CSV}}',
            static::IMPORT_TYPE_{{ENTITY_UPPER}},
        );
    }
}

<?php

/**
 * This file is part of the Spryker Commerce OS.
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace {{NS}}\Zed\{{MODULE}}\Business\DataImport\{{ENTITY}}DataImportStep;

use {{NS}}\Zed\{{MODULE}}\Business\DataSet\{{ENTITY}}DataSetInterface;
use Spryker\Zed\DataImport\Business\Exception\InvalidDataException;
use Spryker\Zed\DataImport\Business\Model\DataImportStep\DataImportStepInterface;
use Spryker\Zed\DataImport\Business\Model\DataSet\DataSetInterface;

class {{ENTITY}}RequiredFieldValidatorStep implements DataImportStepInterface
{
    /**
     * @var list<string>
     */
    protected const {{CONST_ARRAY}}REQUIRED_FIELDS = [
{{REQUIRED}}
    ];

    public function execute(DataSetInterface $dataSet): void
    {
        foreach (static::REQUIRED_FIELDS as $field) {
            if (!isset($dataSet[$field]) || trim((string)$dataSet[$field]) === '') {
                throw new InvalidDataException(sprintf('The required field "%s" is empty.', $field));
            }
        }
    }
}

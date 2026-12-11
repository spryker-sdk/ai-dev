<?php

namespace Checked\Zed\Checked\Business\Model;

use Generated\Shared\Transfer\CartChangeTransfer;
use Generated\Shared\Transfer\QuoteTransfer;
use Spryker\Zed\Cart\Business\StorageProvider\NonPersistentProvider;

// Extends a core class, no test: counted as core-extended without test, also when the exit code is 3.
class ExtendedProvider extends NonPersistentProvider
{
    public function addItems(CartChangeTransfer $cartChangeTransfer): QuoteTransfer
    {
        return parent::addItems($cartChangeTransfer);
    }
}

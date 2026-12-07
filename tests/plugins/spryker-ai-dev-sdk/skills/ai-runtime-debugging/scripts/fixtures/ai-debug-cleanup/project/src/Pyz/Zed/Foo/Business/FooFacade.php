<?php

namespace Pyz\Zed\Foo\Business;

use Generated\Shared\Transfer\BarTransfer;
use Spryker\Zed\Kernel\Business\AbstractFacade;

class FooFacade extends AbstractFacade implements FooFacadeInterface
{
    public function doSomething(BarTransfer $barTransfer): BarTransfer
    {
        return $this->getFactory()->createBarProcessor()->process($barTransfer);
    }
}

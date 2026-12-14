<?php

namespace Pyz\Zed\Foo\Business;

use Generated\Shared\Transfer\BarTransfer;
use Spryker\Shared\Log\LoggerTrait;
use Spryker\Zed\Kernel\Business\AbstractFacade;

class FooFacade extends AbstractFacade implements FooFacadeInterface
{
    use LoggerTrait;

    public function doSomething(BarTransfer $barTransfer): BarTransfer
    {
        $this->getLogger()->notice('Foo processed a bar', ['idBar' => $barTransfer->getIdBar()]);

        return $this->getFactory()->createBarProcessor()->process($barTransfer);
    }
}

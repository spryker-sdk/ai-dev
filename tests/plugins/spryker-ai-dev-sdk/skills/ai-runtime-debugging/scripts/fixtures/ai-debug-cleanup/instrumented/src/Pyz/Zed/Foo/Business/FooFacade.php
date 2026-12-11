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
        $this->getLogger()->info('[AI-DEBUG] FooFacade::doSomething entered token=abcd1234secret', [
            'idBar' => $barTransfer->getIdBar(),
        ]);
        file_put_contents(
            '/data/data/tmp/ai-debug.log',
            sprintf("[%s] %s\n", date('c'), __METHOD__),
            FILE_APPEND
        );

        return $this->getFactory()->createBarProcessor()->process($barTransfer);
    }
}

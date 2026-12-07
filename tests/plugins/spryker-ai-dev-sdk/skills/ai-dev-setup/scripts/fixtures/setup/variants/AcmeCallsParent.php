<?php

declare(strict_types = 1);

namespace Acme\Zed\Console;

use Pyz\Zed\Console\ConsoleDependencyProvider as PyzConsoleDependencyProvider;
use Spryker\Zed\Kernel\Container;

class ConsoleDependencyProvider extends PyzConsoleDependencyProvider
{
    /**
     * @return array<\Symfony\Component\Console\Command\Command>
     */
    protected function getConsoleCommands(Container $container): array
    {
        $commands = parent::getConsoleCommands($container);

        return $commands;
    }
}

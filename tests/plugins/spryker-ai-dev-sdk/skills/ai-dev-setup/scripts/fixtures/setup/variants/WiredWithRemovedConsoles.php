<?php

declare(strict_types = 1);

namespace Pyz\Zed\Console;

use Spryker\Zed\Console\ConsoleDependencyProvider as SprykerConsoleDependencyProvider;
use Spryker\Zed\Kernel\Container;
use SprykerSdk\Zed\AiDev\Communication\Console\AiToolSetupConsole;
use SprykerSdk\Zed\AiDev\Communication\Console\GeneratePromptsConsole;
use SprykerSdk\Zed\AiDev\Communication\Console\GenerateSkillsConsole;
use SprykerSdk\Zed\AiDev\Communication\Console\McpServerConsole;

class ConsoleDependencyProvider extends SprykerConsoleDependencyProvider
{
    /**
     * @return array<\Symfony\Component\Console\Command\Command>
     */
    protected function getConsoleCommands(Container $container): array
    {
        $commands = [];

        if (class_exists(McpServerConsole::class)) {
            $commands[] = new McpServerConsole();
        }

        if (class_exists(AiToolSetupConsole::class)) {
            $commands[] = new AiToolSetupConsole();
        }

        $commands[] = new GeneratePromptsConsole();
        $commands[] = new GenerateSkillsConsole();

        return $commands;
    }
}

<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

namespace SprykerSdkTest\Zed\AiDev\Communication\AiToolSetup;

use Codeception\Test\Unit;
use ReflectionClass;
use SprykerSdk\Zed\AiDev\AiDevConfig;
use SprykerSdk\Zed\AiDev\Communication\AiToolSetup\AiToolArtifactGenerator;
use SprykerSdk\Zed\AiDev\Communication\AiToolSetup\ArtifactMode;
use SprykerSdk\Zed\AiDev\Communication\AiToolSetup\RuleFrontmatterTransformer;

/**
 * @group AiDev
 * @group Communication
 * @group AiToolSetup
 * @group AiToolArtifactGenerator
 */
class AiToolArtifactGeneratorTest extends Unit
{
    /**
     * Agent files end in ".agent.md", which GitHub Copilot requires and Claude Code accepts. Example
     * artifacts must keep that compound extension intact, so the suffix lands on the agent name.
     *
     * @dataProvider agentFileNameDataProvider
     */
    public function testResolveAgentFileName(string $fileName, ArtifactMode $mode, string $expected): void
    {
        // Arrange
        $reflection = new ReflectionClass(AiToolArtifactGenerator::class);
        $generator = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('resolveAgentFileName');
        $method->setAccessible(true);

        // Act
        $result = $method->invoke($generator, $fileName, $mode);

        // Assert
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, \SprykerSdk\Zed\AiDev\Communication\AiToolSetup\ArtifactMode, string}>
     */
    public function agentFileNameDataProvider(): array
    {
        return [
            'example mode keeps the .agent.md extension together' => [
                'spryker-verifier.agent.md',
                ArtifactMode::Example,
                'spryker-verifier-example.agent.md',
            ],
            'real mode leaves the file name alone' => [
                'spryker-verifier.agent.md',
                ArtifactMode::Real,
                'spryker-verifier.agent.md',
            ],
            'a plain .md agent still gets the suffix before its extension' => [
                'legacy-agent.md',
                ArtifactMode::Example,
                'legacy-agent-example.md',
            ],
            'a file without an extension gets the suffix appended' => [
                'noext',
                ArtifactMode::Example,
                'noext-example',
            ],
        ];
    }

    /**
     * "disallowedTools" names Claude Code tools. Claude Code keeps the key; every other tool gets the
     * agent without it, and the rest of the file stays byte for byte the same.
     *
     * @dataProvider agentFrontmatterDataProvider
     */
    public function testGenerateAgentsKeepsDisallowedToolsOnlyForClaudeCode(string $tool, string $source, string $expected): void
    {
        // Arrange
        $root = sys_get_temp_dir() . '/ai-dev-agents-' . uniqid();
        mkdir($root . '/source', 0777, true);
        file_put_contents($root . '/source/helper.agent.md', $source);

        $config = $this->getMockBuilder(AiDevConfig::class)
            ->onlyMethods(['getToolArtifacts', 'getAgentsExamplesDirectory'])
            ->getMock();
        $config->method('getToolArtifacts')->willReturn(['agents_dir' => 'agents']);
        $config->method('getAgentsExamplesDirectory')->willReturn($root . '/source');

        $generator = new AiToolArtifactGenerator($root, $config, new RuleFrontmatterTransformer());

        // Act
        $generated = $generator->generateAgents($tool);
        $content = (string)file_get_contents($root . '/agents/helper.agent.md');

        // Assert
        $this->assertSame([$root . '/agents/helper.agent.md'], $generated);
        $this->assertSame($expected, $content);

        array_map('unlink', [$root . '/source/helper.agent.md', $root . '/agents/helper.agent.md']);
        rmdir($root . '/source');
        rmdir($root . '/agents');
        rmdir($root);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function agentFrontmatterDataProvider(): array
    {
        $source = "---\nname: helper\ndisallowedTools: Write, Edit\ndescription: Helper.\n---\n\nBody with disallowedTools: Write\n";
        $stripped = "---\nname: helper\ndescription: Helper.\n---\n\nBody with disallowedTools: Write\n";
        $list = "---\nname: helper\ndisallowedTools:\n  - Write\n- Edit\ndescription: Helper.\n---\nBody\n";

        return [
            'Claude Code keeps the key' => ['Claude Code', $source, $source],
            'GitHub Copilot drops the key and keeps the body' => ['GitHub Copilot', $source, $stripped],
            'Cursor drops the key' => ['Cursor', $source, $stripped],
            'a YAML list value is dropped with its lines' => ['GitHub Copilot', $list, "---\nname: helper\ndescription: Helper.\n---\nBody\n"],
            'an agent without the key stays the same' => ['GitHub Copilot', "---\nname: helper\n---\nBody\n", "---\nname: helper\n---\nBody\n"],
        ];
    }
}

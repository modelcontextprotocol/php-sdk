<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Skill;

use Mcp\Schema\Extension\Skills\GetSkillRequest;
use Mcp\Schema\Extension\Skills\ListSkillsRequest;
use Mcp\Server\Exception\InvalidArgumentException;
use Mcp\Server\Handler\Request\Skills\GetSkillHandler;
use Mcp\Server\Handler\Request\Skills\ListSkillsHandler;
use Mcp\Server\Skill\SkillRegistry;
use Mcp\Server\Skill\SkillsExtension;
use PHPUnit\Framework\TestCase;

class SkillsExtensionTest extends TestCase
{
    public function testDescribesTheSkillsExtension(): void
    {
        $extension = new SkillsExtension(new SkillRegistry());

        $this->assertSame('io.modelcontextprotocol/skills', (string) $extension->getId());
        $this->assertSame([], $extension->getCapabilities());
        $this->assertSame([ListSkillsRequest::class, GetSkillRequest::class], $extension->getMessages());
    }

    public function testServesListAndGetHandlers(): void
    {
        $handlers = [...(new SkillsExtension(new SkillRegistry()))->getRequestHandlers()];

        $this->assertCount(2, $handlers);
        $this->assertInstanceOf(ListSkillsHandler::class, $handlers[0]);
        $this->assertInstanceOf(GetSkillHandler::class, $handlers[1]);
    }

    public function testRejectsAPageSizeBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SkillsExtension(new SkillRegistry(), 0);
    }
}

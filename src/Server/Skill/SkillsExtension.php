<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Skill;

use Mcp\Schema\Extension\ExtensionIdentifier;
use Mcp\Schema\Extension\Skills\McpSkills;
use Mcp\Server\Exception\InvalidArgumentException;
use Mcp\Server\Extension\ServerExtensionInterface;
use Mcp\Server\Handler\Request\Skills\GetSkillHandler;
use Mcp\Server\Handler\Request\Skills\ListSkillsHandler;

/**
 * Serves `skills/list` and `skills/get` from a {@see SkillRegistry}.
 *
 * Enable it with {@see \Mcp\Server\Builder::addSkillsFromDirectory()}, which builds and owns the
 * registry. Or pass your own registry to {@see \Mcp\Server\Builder::enableExtension()} and fill it
 * with {@see SkillProvider::registerInto()}. Pick one: `addSkillsFromDirectory()` always enables
 * its own instance and throws if the extension is already enabled.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class SkillsExtension implements ServerExtensionInterface
{
    private readonly McpSkills $schema;

    public function __construct(
        private readonly SkillRegistry $registry,
        private readonly int $pageSize = 20,
    ) {
        if ($pageSize < 1) {
            throw new InvalidArgumentException('The page size of skills/list must be at least 1.');
        }

        $this->schema = new McpSkills();
    }

    public function getId(): ExtensionIdentifier
    {
        return $this->schema->getId();
    }

    public function getCapabilities(): array
    {
        return $this->schema->getCapabilities();
    }

    public function getMessages(): array
    {
        return $this->schema->getMessages();
    }

    public function getRequestHandlers(): iterable
    {
        yield new ListSkillsHandler($this->registry, $this->pageSize);
        yield new GetSkillHandler($this->registry);
    }
}

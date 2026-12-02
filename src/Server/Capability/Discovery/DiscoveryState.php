<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Capability\Discovery;

use Mcp\Server\Capability\Registry\PromptReference;
use Mcp\Server\Capability\Registry\ResourceReference;
use Mcp\Server\Capability\Registry\ResourceTemplateReference;
use Mcp\Server\Capability\Registry\ToolReference;

/**
 * Represents the state of discovered MCP capabilities.
 *
 * This class encapsulates all discovered elements (tools, resources, prompts, resource templates)
 * and provides methods to apply this state to a registry.
 *
 * @author Xentixar <xentixar@gmail.com>
 */
final class DiscoveryState
{
    /**
     * @param array<string, ToolReference>             $tools
     * @param array<string, ResourceReference>         $resources
     * @param array<string, PromptReference>           $prompts
     * @param array<string, ResourceTemplateReference> $resourceTemplates
     * @param array<string, list<string>>              $toolGroups        tool name to the groups scoping it
     */
    public function __construct(
        private readonly array $tools = [],
        private readonly array $resources = [],
        private readonly array $prompts = [],
        private readonly array $resourceTemplates = [],
        private readonly array $toolGroups = [],
    ) {
    }

    /**
     * @return array<string, ToolReference>
     */
    public function getTools(): array
    {
        return $this->tools;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getToolGroups(): array
    {
        return $this->toolGroups;
    }

    /**
     * @return array<string, ResourceReference>
     */
    public function getResources(): array
    {
        return $this->resources;
    }

    /**
     * @return array<string, PromptReference>
     */
    public function getPrompts(): array
    {
        return $this->prompts;
    }

    /**
     * @return array<string, ResourceTemplateReference>
     */
    public function getResourceTemplates(): array
    {
        return $this->resourceTemplates;
    }

    /**
     * Returns the subset of this state whose keys are absent from $next.
     *
     * Asymmetric by design: entries whose keys exist in both states are excluded
     * regardless of value. Used to identify owned entries that a fresh discovery
     * no longer produces.
     */
    public function obsoletedBy(self $next): self
    {
        return new self(
            array_diff_key($this->tools, $next->tools),
            array_diff_key($this->resources, $next->resources),
            array_diff_key($this->prompts, $next->prompts),
            array_diff_key($this->resourceTemplates, $next->resourceTemplates),
        );
    }

    /**
     * Check if this state contains any discovered elements.
     */
    public function isEmpty(): bool
    {
        return empty($this->tools)
            && empty($this->resources)
            && empty($this->prompts)
            && empty($this->resourceTemplates);
    }

    /**
     * Get the total count of discovered elements.
     */
    public function getElementCount(): int
    {
        return \count($this->tools)
            + \count($this->resources)
            + \count($this->prompts)
            + \count($this->resourceTemplates);
    }

    /**
     * Get a breakdown of discovered elements by type.
     *
     * @return array{tools: int, resources: int, prompts: int, resourceTemplates: int}
     */
    public function getElementCounts(): array
    {
        return [
            'tools' => \count($this->tools),
            'resources' => \count($this->resources),
            'prompts' => \count($this->prompts),
            'resourceTemplates' => \count($this->resourceTemplates),
        ];
    }
}

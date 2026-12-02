<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Schema\Extension\Groups;

use Mcp\Schema\Enum\CacheScope;
use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\JsonRpc\ResultInterface;
use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Tool;

/**
 * The server's response to a groups/get request: how to use the group, and the
 * complete definitions of the primitives scoped to it.
 *
 * @phpstan-import-type ToolData from Tool
 * @phpstan-import-type PromptData from Prompt
 * @phpstan-import-type ResourceDefinitionData from ResourceDefinition
 * @phpstan-import-type GroupData from Group
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class GetGroupResult implements ResultInterface
{
    /**
     * @param ?string                       $instructions markdown: how to use the group once selected
     * @param list<Tool>|null               $tools
     * @param list<Prompt>|null             $prompts
     * @param list<ResourceDefinition>|null $resources
     * @param list<Group>|null              $groups       child groups, each fetched with its own groups/get
     * @param ?int                          $ttlMs        how long a client may consider the group fresh, in milliseconds
     */
    public function __construct(
        public readonly ?string $instructions = null,
        public readonly ?array $tools = null,
        public readonly ?array $prompts = null,
        public readonly ?array $resources = null,
        public readonly ?array $groups = null,
        public readonly ?int $ttlMs = null,
        public readonly ?CacheScope $cacheScope = null,
    ) {
        if (null !== $this->ttlMs && $this->ttlMs < 0) {
            throw new InvalidArgumentException(\sprintf('A groups/get "ttlMs" must be zero or more, got %d.', $this->ttlMs));
        }
    }

    /**
     * @param array{
     *     instructions?: string,
     *     tools?: list<ToolData>,
     *     prompts?: list<PromptData>,
     *     resources?: list<ResourceDefinitionData>,
     *     groups?: list<GroupData>,
     *     ttlMs?: int,
     *     cacheScope?: string,
     * } $data
     */
    public static function fromArray(array $data): self
    {
        if (isset($data['instructions']) && !\is_string($data['instructions'])) {
            throw new InvalidArgumentException('Invalid "instructions" in GetGroupResult data.');
        }

        foreach (['tools', 'prompts', 'resources', 'groups'] as $member) {
            if (isset($data[$member]) && !\is_array($data[$member])) {
                throw new InvalidArgumentException(\sprintf('Invalid "%s" array in GetGroupResult data.', $member));
            }
        }

        return new self(
            $data['instructions'] ?? null,
            isset($data['tools']) ? array_values(array_map(Tool::fromArray(...), $data['tools'])) : null,
            isset($data['prompts']) ? array_values(array_map(Prompt::fromArray(...), $data['prompts'])) : null,
            isset($data['resources']) ? array_values(array_map(ResourceDefinition::fromArray(...), $data['resources'])) : null,
            isset($data['groups']) ? array_values(array_map(Group::fromArray(...), $data['groups'])) : null,
            isset($data['ttlMs']) && \is_int($data['ttlMs']) ? $data['ttlMs'] : null,
            isset($data['cacheScope']) && \is_string($data['cacheScope']) ? CacheScope::tryFrom($data['cacheScope']) : null,
        );
    }

    /**
     * @return array{
     *     instructions?: string,
     *     tools?: list<Tool>,
     *     prompts?: list<Prompt>,
     *     resources?: list<ResourceDefinition>,
     *     groups?: list<Group>,
     *     ttlMs?: int,
     *     cacheScope?: string,
     * }
     */
    public function jsonSerialize(): array
    {
        $data = [];

        if (null !== $this->instructions) {
            $data['instructions'] = $this->instructions;
        }

        if (null !== $this->tools) {
            $data['tools'] = array_values($this->tools);
        }

        if (null !== $this->prompts) {
            $data['prompts'] = array_values($this->prompts);
        }

        if (null !== $this->resources) {
            $data['resources'] = array_values($this->resources);
        }

        if (null !== $this->groups) {
            $data['groups'] = array_values($this->groups);
        }

        if (null !== $this->ttlMs) {
            $data['ttlMs'] = $this->ttlMs;
        }

        if (null !== $this->cacheScope) {
            $data['cacheScope'] = $this->cacheScope->value;
        }

        return $data;
    }
}

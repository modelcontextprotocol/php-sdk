<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Extension\Groups;

use Mcp\Schema\Extension\Groups\Group;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\InvalidArgumentException;
use Mcp\Server\Exception\LogicException;

/**
 * The groups a server declares, and which tools each one scopes.
 *
 * Membership is by tool name, as `tools/call` routes by name: the tools
 * themselves stay in the {@see RegistryInterface}, so
 * any registry keeps serving them.
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class GroupRegistry
{
    private const NAME_PATTERN = '/^(?=.{1,64}$)[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @var array<string, Group> */
    private array $groups = [];

    /** @var array<string, string> */
    private array $instructions = [];

    /** @var array<string, list<string>> tool name to the groups scoping it */
    private array $toolGroups = [];

    /**
     * @throws InvalidArgumentException if the name breaks the naming rules
     * @throws LogicException           if a group of that name is already declared
     */
    public function addGroup(Group $group, ?string $instructions = null): void
    {
        if (!preg_match(self::NAME_PATTERN, $group->name)) {
            throw new InvalidArgumentException(\sprintf('Group name "%s" is invalid: use 1 to 64 lowercase letters, digits and hyphens, with no leading, trailing or consecutive hyphens.', $group->name));
        }

        if (isset($this->groups[$group->name])) {
            throw new LogicException(\sprintf('Group "%s" is already declared.', $group->name));
        }

        $this->groups[$group->name] = $group;

        if (null !== $instructions) {
            $this->instructions[$group->name] = $instructions;
        }
    }

    public function hasGroup(string $name): bool
    {
        return isset($this->groups[$name]);
    }

    /**
     * @return list<Group> in declaration order
     */
    public function getGroups(): array
    {
        return array_values($this->groups);
    }

    public function getInstructions(string $name): ?string
    {
        return $this->instructions[$name] ?? null;
    }

    /**
     * Places a tool in the given groups, replacing its previous placement. An
     * empty list makes it top-level again.
     *
     * @param list<string> $groups
     *
     * @throws InvalidArgumentException if a group is not declared
     */
    public function scopeTool(string $tool, array $groups): void
    {
        foreach ($groups as $group) {
            if (!isset($this->groups[$group])) {
                throw new InvalidArgumentException(\sprintf('Tool "%s" is scoped to group "%s", which is not declared.', $tool, $group));
            }
        }

        unset($this->toolGroups[$tool]);

        if ([] !== $groups) {
            $this->toolGroups[$tool] = array_values(array_unique($groups));
        }
    }

    public function isScopedTool(string $tool): bool
    {
        return isset($this->toolGroups[$tool]);
    }

    /**
     * @return list<string>
     */
    public function getToolGroups(string $tool): array
    {
        return $this->toolGroups[$tool] ?? [];
    }

    /**
     * The registered tools each group scopes, in registry order. A scoped tool
     * the registry no longer holds is not part of its groups.
     *
     * @return array<string, list<Tool>>
     */
    public function resolveTools(RegistryInterface $registry): array
    {
        $resolved = [];
        foreach ($registry->getTools()->references as $tool) {
            foreach ($this->toolGroups[$tool->name] ?? [] as $group) {
                $resolved[$group][] = $tool;
            }
        }

        return $resolved;
    }

    /**
     * Whether the group has anything to return: a group result must hold at
     * least instructions or one primitive.
     *
     * @param array<string, list<Tool>> $resolvedTools as returned by {@see self::resolveTools()}
     */
    public function hasContents(string $name, array $resolvedTools): bool
    {
        return isset($this->instructions[$name]) || [] !== ($resolvedTools[$name] ?? []);
    }
}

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

use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\ConfigurationException;

/**
 * Runs after every other loader, once the tools scoped to each group are known,
 * and refuses a group that would answer `groups/get` with nothing.
 *
 * @internal
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class RejectEmptyGroupsLoader implements LoaderInterface
{
    public function __construct(
        private readonly GroupRegistry $groups,
    ) {
    }

    public function load(RegistryInterface $registry): void
    {
        $resolvedTools = $this->groups->resolveTools($registry);

        foreach ($this->groups->getGroups() as $group) {
            if (!$this->groups->hasContents($group->name, $resolvedTools)) {
                throw new ConfigurationException(\sprintf('Group "%s" has neither instructions nor tools.', $group->name));
            }
        }
    }
}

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

use Mcp\Schema\Extension\ExtensionIdentifier;
use Mcp\Schema\Extension\ExtensionInterface;

/**
 * The groups extension (io.modelcontextprotocol/groups): named bundles of tools
 * a client discovers with `groups/list` and fetches with `groups/get`.
 *
 * On a server, {@see \Mcp\Server\Builder::addGroup()} enables it.
 *
 * @see https://github.com/modelcontextprotocol/progressive-disclosure-wg/pull/19
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class Groups implements ExtensionInterface
{
    public const EXTENSION_ID = 'io.modelcontextprotocol/groups';

    public function getId(): ExtensionIdentifier
    {
        return new ExtensionIdentifier(self::EXTENSION_ID);
    }

    /**
     * @return array{}
     */
    public function getCapabilities(): array
    {
        return [];
    }

    public function getMessages(): array
    {
        return [ListGroupsRequest::class, GetGroupRequest::class];
    }
}

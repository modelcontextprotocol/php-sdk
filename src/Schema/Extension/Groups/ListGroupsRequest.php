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

use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\JsonRpc\Request;

/**
 * Sent from the client to list the groups the server offers.
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class ListGroupsRequest extends Request
{
    public function __construct(
        public readonly ?string $cursor = null,
    ) {
    }

    public static function getMethod(): string
    {
        return 'groups/list';
    }

    protected static function fromParams(?array $params): static
    {
        if (isset($params['cursor']) && !\is_string($params['cursor'])) {
            throw new InvalidArgumentException('Invalid "cursor" parameter for groups/list.');
        }

        return new self($params['cursor'] ?? null);
    }

    /**
     * @return array{cursor: string}|null
     */
    protected function getParams(): ?array
    {
        return null === $this->cursor ? null : ['cursor' => $this->cursor];
    }
}

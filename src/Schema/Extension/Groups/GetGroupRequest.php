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
 * Sent from the client to fetch the instructions and contents of a group.
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class GetGroupRequest extends Request
{
    public function __construct(
        public readonly string $name,
    ) {
    }

    public static function getMethod(): string
    {
        return 'groups/get';
    }

    protected static function fromParams(?array $params): static
    {
        if (!isset($params['name']) || !\is_string($params['name']) || '' === $params['name']) {
            throw new InvalidArgumentException('Missing or invalid "name" parameter for groups/get.');
        }

        return new self($params['name']);
    }

    /**
     * @return array{name: string}
     */
    protected function getParams(): array
    {
        return ['name' => $this->name];
    }
}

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

/**
 * The server's response to a groups/list request.
 *
 * @phpstan-import-type GroupData from Group
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class ListGroupsResult implements ResultInterface
{
    /**
     * @param list<Group> $groups
     * @param ?int        $ttlMs  how long a client may consider the listing fresh, in milliseconds
     */
    public function __construct(
        public readonly array $groups,
        public readonly ?string $nextCursor = null,
        public readonly ?int $ttlMs = null,
        public readonly ?CacheScope $cacheScope = null,
    ) {
        if (null !== $this->ttlMs && $this->ttlMs < 0) {
            throw new InvalidArgumentException(\sprintf('A groups/list "ttlMs" must be zero or more, got %d.', $this->ttlMs));
        }
    }

    /**
     * @param array{
     *     groups: list<GroupData>,
     *     nextCursor?: string,
     *     ttlMs?: int,
     *     cacheScope?: string,
     * } $data
     */
    public static function fromArray(array $data): self
    {
        if (!isset($data['groups']) || !\is_array($data['groups'])) {
            throw new InvalidArgumentException('Missing or invalid "groups" array in ListGroupsResult data.');
        }

        if (isset($data['nextCursor']) && !\is_string($data['nextCursor'])) {
            throw new InvalidArgumentException('Invalid "nextCursor" in ListGroupsResult data.');
        }

        return new self(
            array_values(array_map(Group::fromArray(...), $data['groups'])),
            $data['nextCursor'] ?? null,
            isset($data['ttlMs']) && \is_int($data['ttlMs']) ? $data['ttlMs'] : null,
            isset($data['cacheScope']) && \is_string($data['cacheScope']) ? CacheScope::tryFrom($data['cacheScope']) : null,
        );
    }

    /**
     * @return array{
     *     groups: list<Group>,
     *     nextCursor?: string,
     *     ttlMs?: int,
     *     cacheScope?: string,
     * }
     */
    public function jsonSerialize(): array
    {
        $data = ['groups' => array_values($this->groups)];

        if (null !== $this->nextCursor) {
            $data['nextCursor'] = $this->nextCursor;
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

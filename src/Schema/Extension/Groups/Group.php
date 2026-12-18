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

/**
 * A group as `groups/list` lists it: what it is and when to select it, never its contents.
 *
 * @phpstan-type GroupData array{
 *     name: string,
 *     title?: string,
 *     description: string,
 *     _meta?: array<string, mixed>,
 * }
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class Group implements \JsonSerializable
{
    /**
     * @param string                    $name        unique within the server: 1-64 lowercase alphanumerics and single inner hyphens
     * @param string                    $description model-facing: when to select the group
     * @param array<string, mixed>|null $meta
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly ?string $title = null,
        public readonly ?array $meta = null,
    ) {
    }

    /**
     * @param GroupData $data
     */
    public static function fromArray(array $data): self
    {
        if (!isset($data['name']) || !\is_string($data['name'])) {
            throw new InvalidArgumentException('Missing or invalid "name" in Group data.');
        }

        if (!isset($data['description']) || !\is_string($data['description'])) {
            throw new InvalidArgumentException('Missing or invalid "description" in Group data.');
        }

        if (isset($data['title']) && !\is_string($data['title'])) {
            throw new InvalidArgumentException('Invalid "title" in Group data.');
        }

        if (isset($data['_meta']) && !\is_array($data['_meta'])) {
            throw new InvalidArgumentException('Invalid "_meta" in Group data.');
        }

        return new self($data['name'], $data['description'], $data['title'] ?? null, $data['_meta'] ?? null);
    }

    /**
     * @return GroupData
     */
    public function jsonSerialize(): array
    {
        $data = ['name' => $this->name];

        if (null !== $this->title) {
            $data['title'] = $this->title;
        }

        $data['description'] = $this->description;

        if (null !== $this->meta) {
            $data['_meta'] = $this->meta;
        }

        return $data;
    }
}

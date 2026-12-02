<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Capability\Registry;

use Mcp\Server\Exception\InvalidCursorException;

/**
 * Offset pagination behind an opaque cursor, shared by every `*\/list` the SDK answers.
 *
 * @internal
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class CursorPaginator
{
    /**
     * @template T
     *
     * @param array<int|string, T> $items
     *
     * @return array{list<T>, ?string} the page and the cursor of the next one, if any
     *
     * @throws InvalidCursorException when the cursor was not issued by this paginator or points past the end
     */
    public static function paginate(array $items, int $limit, ?string $cursor = null): array
    {
        $offset = 0;
        if (null !== $cursor) {
            $decodedCursor = base64_decode($cursor, true);

            if (false === $decodedCursor || !is_numeric($decodedCursor)) {
                throw new InvalidCursorException($cursor);
            }

            $offset = (int) $decodedCursor;

            if ($offset < 0 || $offset > \count($items)) {
                throw new InvalidCursorException($cursor);
            }
        }

        $nextOffset = $offset + $limit;

        return [
            array_values(\array_slice($items, $offset, $limit)),
            $nextOffset < \count($items) ? base64_encode((string) $nextOffset) : null,
        ];
    }
}

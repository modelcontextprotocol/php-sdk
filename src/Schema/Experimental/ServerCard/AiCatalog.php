<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Schema\Experimental\ServerCard;

use Mcp\Schema\Exception\InvalidArgumentException;

/**
 * @experimental
 *
 * @phpstan-type CardEntry array{identifier: non-empty-string, url: string}|array{identifier: non-empty-string, data: ServerCard}
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class AiCatalog
{
    public const WELL_KNOWN_PATH = '/.well-known/ai-catalog.json';
    public const MEDIA_TYPE = 'application/ai-catalog+json';

    /**
     * @return list<CardEntry>
     */
    public static function serverCardEntries(object $document): array
    {
        if (!\is_string($document->specVersion ?? null) || '' === $document->specVersion || !\is_array($document->entries ?? null)) {
            throw new InvalidArgumentException('Invalid AI Catalog: expected a specVersion and an entries array.');
        }

        $entries = [];
        foreach ($document->entries as $entry) {
            if (!\is_object($entry) || !\is_string($entry->type ?? null)) {
                throw new InvalidArgumentException('Invalid AI Catalog entry: expected a media type.');
            }

            if (ServerCard::MEDIA_TYPE !== $entry->type) {
                continue;
            }

            $identifier = $entry->identifier ?? null;
            if (!\is_string($identifier) || '' === trim($identifier) || property_exists($entry, 'url') === property_exists($entry, 'data')) {
                throw new InvalidArgumentException('Invalid Server Card catalog entry: expected an identifier and exactly one of url or data.');
            }

            if (\is_string($entry->url ?? null)) {
                DiscoveryUrl::origin($entry->url, allowLoopbackHttp: true);
                $entries[] = ['identifier' => $identifier, 'url' => $entry->url];
            } elseif (\is_object($entry->data ?? null)) {
                $entries[] = ['identifier' => $identifier, 'data' => ServerCard::fromDocument($entry->data)];
            } else {
                throw new InvalidArgumentException('Invalid Server Card catalog entry: expected a URL string or a card object.');
            }
        }

        return $entries;
    }
}

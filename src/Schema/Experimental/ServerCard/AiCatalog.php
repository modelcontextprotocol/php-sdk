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
 * @phpstan-type CardEntry array{identifier: string, url: string}|array{identifier: string, data: \stdClass}
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class AiCatalog
{
    public const WELL_KNOWN_PATH = '/.well-known/ai-catalog.json';
    public const MEDIA_TYPE = 'application/ai-catalog+json';

    /**
     * @param list<CardEntry> $serverCardEntries
     */
    private function __construct(public readonly array $serverCardEntries)
    {
    }

    public static function fromDocument(\stdClass $document): self
    {
        if (!\is_string($document->specVersion ?? null) || '' === trim($document->specVersion) || !\is_array($document->entries ?? null)) {
            throw new InvalidArgumentException('Invalid AI Catalog: expected a specVersion and an entries array.');
        }

        $entries = [];
        foreach ($document->entries as $entry) {
            if (!$entry instanceof \stdClass || !\is_string($entry->type ?? null)) {
                throw new InvalidArgumentException('Invalid AI Catalog entry: expected a media type.');
            }
            if (ServerCard::MEDIA_TYPE !== $entry->type) {
                continue;
            }

            $identifier = $entry->identifier ?? null;
            if (!\is_string($identifier) || '' === trim($identifier) || property_exists($entry, 'url') === property_exists($entry, 'data')) {
                throw new InvalidArgumentException('Invalid Server Card catalog entry: expected an identifier and exactly one of url or data.');
            }
            if (\is_string($entry->url ?? null) && '' !== trim($entry->url)) {
                $entries[] = ['identifier' => $identifier, 'url' => $entry->url];
            } elseif (($entry->data ?? null) instanceof \stdClass) {
                $entries[] = ['identifier' => $identifier, 'data' => $entry->data];
            } else {
                throw new InvalidArgumentException('Invalid Server Card catalog entry: expected a URL string or a card object.');
            }
        }

        return new self($entries);
    }
}

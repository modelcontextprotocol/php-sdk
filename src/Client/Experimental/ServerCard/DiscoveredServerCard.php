<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Client\Experimental\ServerCard;

use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\Experimental\ServerCard\DiscoveryUrl;
use Mcp\Schema\Experimental\ServerCard\ServerCard;

/**
 * An advisory discovery result. The live connection takes precedence.
 *
 * @experimental
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class DiscoveredServerCard
{
    /**
     * @internal created by {@see ServerCardClient}
     */
    public function __construct(
        private readonly ServerCard $card,
        public readonly ?string $sourceUrl = null,
        public readonly ?string $etag = null,
        public readonly ?string $cacheControl = null,
    ) {
    }

    public function advisoryDocument(): \stdClass
    {
        $document = $this->card->jsonSerialize();
        $remotes = $document->remotes ?? [];
        \assert(\is_array($remotes));
        foreach ($remotes as $remote) {
            \assert($remote instanceof \stdClass);
            unset($remote->extensionsInfo);
        }

        return $document;
    }

    /**
     * Returns only the extension information for an HTTPS remote on the card's origin.
     *
     * @param array<string, string> $variables the values to use when connecting
     */
    public function trustedExtensionsInfo(int $remoteIndex, array $variables = []): ?\stdClass
    {
        if (null === $this->sourceUrl) {
            return null;
        }

        $remotes = $this->card->jsonSerialize()->remotes ?? [];
        \assert(\is_array($remotes));
        $remote = $remotes[$remoteIndex] ?? null;
        if (!$remote instanceof \stdClass || !\is_string($remote->url ?? null) || !($remote->extensionsInfo ?? null) instanceof \stdClass) {
            return null;
        }

        $url = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', static fn (array $match): string => $variables[$match[1]] ?? $match[0], $remote->url);
        \assert(null !== $url);
        try {
            if (DiscoveryUrl::origin($this->sourceUrl) === DiscoveryUrl::origin($url)) {
                return $remote->extensionsInfo;
            }
        } catch (InvalidArgumentException) {
            // An unresolved or non-HTTPS URL can never establish trust.
        }

        return null;
    }

    /**
     * @internal
     */
    public function revalidated(?string $etag, ?string $cacheControl): self
    {
        return new self($this->card, $this->sourceUrl, $etag ?? $this->etag, $cacheControl ?? $this->cacheControl);
    }
}

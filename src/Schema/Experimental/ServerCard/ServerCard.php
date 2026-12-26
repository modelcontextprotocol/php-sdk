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
use Mcp\Schema\Exception\RuntimeException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * An advisory, remote-only Server Card.
 *
 * @experimental
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class ServerCard implements \JsonSerializable
{
    public const MEDIA_TYPE = 'application/mcp-server-card+json';
    public const SCHEMA = 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json';

    private static ?object $schema = null;

    private function __construct(private readonly string $json)
    {
    }

    /**
     * @param array<string, mixed>|object $document
     */
    public static function fromDocument(array|object $document): self
    {
        try {
            $json = json_encode((object) $document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
            $data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('Cannot encode Server Card: '.$e->getMessage(), previous: $e);
        }

        $result = (new Validator())->validate($data, self::schema());
        if (null !== $error = $result->error()) {
            throw new InvalidArgumentException('Invalid Server Card: '.(new ErrorFormatter())->formatFlat($error)[0]);
        }

        return new self($json);
    }

    public function jsonSerialize(): \stdClass
    {
        $document = json_decode($this->json, false, 512, \JSON_THROW_ON_ERROR);
        \assert($document instanceof \stdClass);

        return $document;
    }

    private static function schema(): object
    {
        if (null === self::$schema) {
            $json = file_get_contents(__DIR__.'/server-card.schema.json');
            $schema = false === $json ? null : json_decode($json);
            if (!\is_object($schema)) {
                throw new RuntimeException('Cannot load the bundled Server Card schema.');
            }

            self::$schema = $schema;
        }

        return self::$schema;
    }
}

<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Schema\Content;

use Mcp\Schema\Content\BlobResourceContents;
use Mcp\Schema\Content\EmbeddedResource;
use Mcp\Schema\Content\TextResourceContents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmbeddedResourceTest extends TestCase
{
    #[DataProvider('textMimeTypes')]
    public function testFromFileEmbedsUtf8ContentAsText(string $mimeType): void
    {
        $content = '{"name":"café"}';

        $resource = self::fromFile($content, $mimeType);

        $this->assertInstanceOf(TextResourceContents::class, $resource);
        $this->assertSame($content, $resource->text);
        $this->assertSame($mimeType, $resource->mimeType);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textMimeTypes(): iterable
    {
        yield 'json' => ['application/json'];
        yield 'json with charset' => ['application/json; charset=utf-8'];
        yield 'json with charset without space' => ['application/json;charset=UTF-8'];
        yield 'json in uppercase with charset' => ['Application/JSON; charset=utf-8'];
        yield 'xml with charset' => ['application/xml; charset=utf-8'];
        yield 'javascript with charset' => ['application/javascript; charset=utf-8'];
        yield 'yaml with charset' => ['application/yaml; charset=utf-8'];
        yield 'text with charset' => ['text/plain; charset=utf-8'];
        yield 'text in uppercase' => ['Text/Plain'];
    }

    #[DataProvider('blobMimeTypes')]
    public function testFromFileEmbedsContentAsBlob(string $mimeType): void
    {
        $content = "\x89PNG\r\n\x1a\n";

        $resource = self::fromFile($content, $mimeType);

        $this->assertInstanceOf(BlobResourceContents::class, $resource);
        $this->assertSame(base64_encode($content), $resource->blob);
        $this->assertSame($mimeType, $resource->mimeType);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blobMimeTypes(): iterable
    {
        yield 'image' => ['image/png'];
        yield 'image with parameter' => ['image/png; foo=bar'];
        yield 'json subtype' => ['application/json-patch+json'];
        yield 'octet stream with charset' => ['application/octet-stream; charset=utf-8'];
    }

    public function testFromFileEmbedsNonUtf8ContentAsBlob(): void
    {
        $resource = self::fromFile("{\"name\":\"caf\xE9\"}", 'application/json; charset=iso-8859-1');

        $this->assertInstanceOf(BlobResourceContents::class, $resource);
    }

    private static function fromFile(string $content, string $mimeType): TextResourceContents|BlobResourceContents
    {
        $path = tempnam(sys_get_temp_dir(), 'mcp-embedded-resource-');
        self::assertIsString($path);

        try {
            file_put_contents($path, $content);

            return EmbeddedResource::fromFile('file:///resource', $path, $mimeType)->resource;
        } finally {
            unlink($path);
        }
    }
}

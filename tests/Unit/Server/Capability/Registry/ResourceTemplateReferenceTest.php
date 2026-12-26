<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Capability\Registry;

use Mcp\Schema\ResourceTemplate;
use Mcp\Server\Capability\Registry\ResourceTemplateReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResourceTemplateReferenceTest extends TestCase
{
    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('provideUrisWithVariables')]
    public function testExtractVariablesPercentDecodesTheCaptures(string $uriTemplate, string $uri, array $expected): void
    {
        $reference = $this->createReference($uriTemplate);

        $this->assertTrue($reference->matches($uri));
        $this->assertSame($expected, $reference->extractVariables($uri));
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function provideUrisWithVariables(): iterable
    {
        yield 'encoded slash' => ['time://{timezone}', 'time://Europe%2FBerlin', ['timezone' => 'Europe/Berlin']];
        yield 'encoded space' => ['file://docs/{name}', 'file://docs/my%20notes', ['name' => 'my notes']];
        yield 'encoded percent sign' => ['discount://{value}', 'discount://50%25', ['value' => '50%']];
        yield 'encoded UTF-8' => ['city://{name}', 'city://M%C3%A1laga', ['name' => 'Málaga']];
        yield 'plus sign is not a space' => ['math://{expression}', 'math://1+1', ['expression' => '1+1']];
        yield 'invalid escape is left as is' => ['file://docs/{name}', 'file://docs/100%zz', ['name' => '100%zz']];
        yield 'several variables' => ['repo://{owner}/{name}', 'repo://acme%20inc/docs%2Fsite', ['owner' => 'acme inc', 'name' => 'docs/site']];
        yield 'plain values are unchanged' => ['user://{userId}/profile/{section}', 'user://123/profile/settings', ['userId' => '123', 'section' => 'settings']];
    }

    public function testUnencodedSlashStillDoesNotMatchASingleVariable(): void
    {
        $reference = $this->createReference('time://{timezone}');

        $this->assertFalse($reference->matches('time://Europe/Berlin'));
        $this->assertSame([], $reference->extractVariables('time://Europe/Berlin'));
    }

    private function createReference(string $uriTemplate): ResourceTemplateReference
    {
        return new ResourceTemplateReference(new ResourceTemplate($uriTemplate, 'test'), static fn (): string => '');
    }
}

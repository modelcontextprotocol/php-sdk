<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Client\Transport;

use Mcp\Client\Exception\InvalidArgumentException;
use Mcp\Client\Transport\SseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class SseParserTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function delimiterProvider(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CRLF' => ["\r\n"];
        yield 'CR' => ["\r"];
    }

    #[DataProvider('delimiterProvider')]
    #[TestDox('events are split on $_dataName line endings')]
    public function testSplitsEvents(string $eol): void
    {
        $parser = new SseParser(1024);
        $parser->append('data: first'.$eol.$eol.'data: second'.$eol.$eol.'data: thi');

        $this->assertSame(['first', 'second'], self::drain($parser));

        $parser->append('rd'.$eol.$eol);

        $this->assertSame(['third'], self::drain($parser));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mixedBlankLineProvider(): iterable
    {
        yield 'LF then CRLF' => ["\n\r\n"];
        yield 'LF then CR' => ["\n\r"];
        yield 'CRLF then LF' => ["\r\n\n"];
        yield 'CRLF then CR' => ["\r\n\r"];
        yield 'CR then CRLF' => ["\r\r\n"];
    }

    #[DataProvider('mixedBlankLineProvider')]
    #[TestDox('events are split on a blank line whose endings differ ($_dataName)')]
    public function testSplitsOnMixedLineEndings(string $delimiter): void
    {
        $parser = new SseParser(1024);
        $parser->append('id: 1'."\r\n".'data: first'.$delimiter.'id: 2'."\n".'data: second'.$delimiter);

        $this->assertSame([
            ['data' => 'first', 'id' => '1', 'retry' => null],
            ['data' => 'second', 'id' => '2', 'retry' => null],
        ], [$parser->next(), $parser->next()]);
        $this->assertNull($parser->next());
    }

    #[TestDox('a CRLF split across chunks is one line ending')]
    public function testCrlfSplitAcrossChunks(): void
    {
        $parser = new SseParser(1024);
        $parser->append("id: 1\r");
        $parser->append("\ndata: first\r\n\r");

        $this->assertSame(['data' => 'first', 'id' => '1', 'retry' => null], $parser->next());

        $parser->append("\nid: 2\r\ndata: second\r\n\r\n");

        $this->assertSame(['data' => 'second', 'id' => '2', 'retry' => null], $parser->next());
        $this->assertNull($parser->next());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function byteOrderMarkProvider(): iterable
    {
        foreach (self::delimiterProvider() as $name => [$eol]) {
            $event = "\xEF\xBB\xBFdata: first".$eol.$eol;
            yield $name.' in one chunk' => [[$event], $eol];
            yield $name.' after the first byte' => [[substr($event, 0, 1), substr($event, 1)], $eol];
            yield $name.' after the second byte' => [[substr($event, 0, 2), substr($event, 2)], $eol];
            yield $name.' byte by byte' => [str_split($event), $eol];
        }
    }

    /**
     * @param list<string> $chunks
     */
    #[DataProvider('byteOrderMarkProvider')]
    public function testLeadingByteOrderMarkAcrossChunks(array $chunks, string $eol): void
    {
        $parser = new SseParser(1024);
        $data = [];
        foreach ($chunks as $chunk) {
            $this->assertTrue($parser->append($chunk));
            $data = [...$data, ...self::drain($parser)];
        }

        $this->assertSame(['first'], $data);

        $parser->append('data: second'.$eol.$eol);
        $this->assertSame(['second'], self::drain($parser));
    }

    public function testLeadingByteOrderMarkPreservesResumptionFields(): void
    {
        $parser = new SseParser(1024);
        $parser->append("\xEF\xBB\xBFid: 0\nretry: 500\ndata:\n\n");

        $this->assertSame(['data' => '', 'id' => '0', 'retry' => 500], $parser->next());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function nonLeadingByteOrderMarkProvider(): iterable
    {
        yield 'second BOM at the beginning' => ["\xEF\xBB\xBF\xEF\xBB\xBFdata: ignored\n\n", ['']];
        yield 'after a blank line' => ["\n\n\xEF\xBB\xBFdata: ignored\n\n", ['']];
        yield 'after a comment' => [": comment\n\n\xEF\xBB\xBFdata: ignored\n\n", ['', '']];
        yield 'in a later event' => ["data: first\n\n\xEF\xBB\xBFdata: ignored\n\n", ['first', '']];
        yield 'inside data' => ["data: \xEF\xBB\xBFtext\n\n", ["\xEF\xBB\xBFtext"]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('nonLeadingByteOrderMarkProvider')]
    public function testNonLeadingByteOrderMarkIsPreserved(string $stream, array $expected): void
    {
        $parser = new SseParser(1024);
        $parser->append($stream);

        $this->assertSame($expected, self::drain($parser));
    }

    public function testResetStartsANewStreamWithItsOwnByteOrderMark(): void
    {
        $parser = new SseParser(1024);
        $parser->append("data: first\n\n");
        $this->assertSame(['first'], self::drain($parser));

        $parser->reset();
        $parser->append("\xEF\xBB\xBFdata: second\n\n");

        $this->assertSame(['second'], self::drain($parser));
    }

    public function testRestStripsALeadingByteOrderMark(): void
    {
        $parser = new SseParser(1024);
        $parser->append("\xEF\xBB\xBFdata: last");

        $this->assertNull($parser->next());
        $this->assertSame(['data' => 'last', 'id' => null, 'retry' => null], $parser->rest());
        $this->assertNull($parser->rest());
    }

    #[TestDox('fields follow the SSE specification')]
    public function testParsesFields(): void
    {
        $parser = new SseParser(1024);
        $parser->append(": comment\nid: 42\nretry: 500\nevent: message\ndata: one\ndata:  two\ndata\n\n");

        $this->assertSame(['data' => "one\n two\n", 'id' => '42', 'retry' => 500], $parser->next());
    }

    #[TestDox('an ID containing NUL and a retry value that is not an integer are ignored')]
    public function testIgnoresInvalidIdAndRetry(): void
    {
        $parser = new SseParser(1024);
        $parser->append("id: a\0b\nretry: 1.5\n\nretry: 99999999999999999999\ndata: x\n\n");

        $this->assertSame(['data' => '', 'id' => null, 'retry' => null], $parser->next());
        $this->assertSame(['data' => 'x', 'id' => null, 'retry' => null], $parser->next());
    }

    #[TestDox('blank events are skipped')]
    public function testSkipsBlankEvents(): void
    {
        $parser = new SseParser(1024);
        $parser->append("\n\n \n\ndata: x\n\n");

        $this->assertSame(['x'], self::drain($parser));
    }

    #[TestDox('the rest of an ended stream is returned once, even when truncated')]
    public function testRest(): void
    {
        $parser = new SseParser(1024);
        $parser->append("id: 1\ndata: {\"trunc");

        $this->assertNull($parser->next());
        $this->assertSame(['data' => '{"trunc', 'id' => '1', 'retry' => null], $parser->rest());
        $this->assertNull($parser->rest());
    }

    #[TestDox('a chunk that would exceed the buffer cap is refused')]
    public function testRefusesChunkOverCap(): void
    {
        $parser = new SseParser(8);

        $this->assertTrue($parser->append('data: x'));
        $this->assertFalse($parser->append('yz'));
        $this->assertSame(7, $parser->bufferedBytes());
    }

    #[TestDox('the buffer cap must be a positive number of bytes')]
    public function testRejectsNonPositiveCap(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SseParser(0);
    }

    /**
     * @return list<string>
     */
    private static function drain(SseParser $parser): array
    {
        $data = [];
        while (null !== ($event = $parser->next())) {
            $data[] = $event['data'];
        }

        return $data;
    }
}

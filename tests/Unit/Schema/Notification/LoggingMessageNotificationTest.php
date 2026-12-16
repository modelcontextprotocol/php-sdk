<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Schema\Notification;

use Mcp\Schema\Enum\LoggingLevel;
use Mcp\Schema\MessageFactory;
use Mcp\Schema\Notification\LoggingMessageNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoggingMessageNotificationTest extends TestCase
{
    #[DataProvider('provideData')]
    public function testDataKeepsItsTypeThroughTheFactory(mixed $data): void
    {
        $json = json_encode(new LoggingMessageNotification(LoggingLevel::Info, $data, 'audit'), \JSON_THROW_ON_ERROR);

        $parsed = MessageFactory::make()->create($json);

        $this->assertInstanceOf(LoggingMessageNotification::class, $parsed);
        $this->assertSame($data, $parsed->data);
        $this->assertSame($json, json_encode($parsed, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideData(): iterable
    {
        yield 'object' => [['user' => 'alice', 'count' => 3]];
        yield 'nested object' => [['request' => ['id' => 7, 'tags' => ['a', 'b']], 'ok' => true]];
        yield 'list' => [[1, 2, 3]];
        yield 'string' => ['plain string'];
        yield 'int' => [42];
        yield 'float' => [1.5];
        yield 'bool' => [true];
    }
}

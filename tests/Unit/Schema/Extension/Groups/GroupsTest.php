<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Schema\Extension\Groups;

use Mcp\Schema\Enum\CacheScope;
use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\Extension\ExtensionInterface;
use Mcp\Schema\Extension\Groups\GetGroupRequest;
use Mcp\Schema\Extension\Groups\GetGroupResult;
use Mcp\Schema\Extension\Groups\Group;
use Mcp\Schema\Extension\Groups\Groups;
use Mcp\Schema\Extension\Groups\ListGroupsRequest;
use Mcp\Schema\Extension\Groups\ListGroupsResult;
use Mcp\Schema\MessageFactory;
use Mcp\Schema\Tool;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

class GroupsTest extends TestCase
{
    #[TestDox('The extension announces an empty capability and defines groups/list and groups/get')]
    public function testExtension(): void
    {
        $extension = new Groups();

        $this->assertInstanceOf(ExtensionInterface::class, $extension);
        $this->assertSame('io.modelcontextprotocol/groups', (string) $extension->getId());
        $this->assertSame([], $extension->getCapabilities());
        $this->assertSame([ListGroupsRequest::class, GetGroupRequest::class], $extension->getMessages());
        $this->assertSame('groups/list', ListGroupsRequest::getMethod());
        $this->assertSame('groups/get', GetGroupRequest::getMethod());
    }

    public function testGroupRoundTrip(): void
    {
        $data = ['name' => 'billing', 'title' => 'Billing', 'description' => 'Refunds and invoices.', '_meta' => ['com.example/x' => 1]];

        $group = Group::fromArray($data);

        $this->assertSame('billing', $group->name);
        $this->assertSame('Billing', $group->title);
        $this->assertSame('Refunds and invoices.', $group->description);
        $this->assertSame(['com.example/x' => 1], $group->meta);
        $this->assertSame($data, $group->jsonSerialize());
    }

    public function testGroupOmitsUnsetOptionalFields(): void
    {
        $this->assertSame(['name' => 'billing', 'description' => 'Refunds.'], (new Group('billing', 'Refunds.'))->jsonSerialize());
    }

    public function testGroupRequiresNameAndDescription(): void
    {
        $this->expectException(InvalidArgumentException::class);

        /* @phpstan-ignore argument.type */
        Group::fromArray(['name' => 'billing']);
    }

    public function testListGroupsRequestDecodesCursor(): void
    {
        $request = MessageFactory::make(additional: [ListGroupsRequest::class])->create(
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'groups/list', 'params' => ['cursor' => 'abc']], \JSON_THROW_ON_ERROR),
        );

        $this->assertInstanceOf(ListGroupsRequest::class, $request);
        $this->assertSame('abc', $request->cursor);
    }

    public function testGetGroupRequestDecodesName(): void
    {
        $request = MessageFactory::make(additional: [GetGroupRequest::class])->create(
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'groups/get', 'params' => ['name' => 'billing']], \JSON_THROW_ON_ERROR),
        );

        $this->assertInstanceOf(GetGroupRequest::class, $request);
        $this->assertSame('billing', $request->name);
    }

    public function testGetGroupRequestRequiresName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        GetGroupRequest::fromArray(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'groups/get', 'params' => []]);
    }

    public function testListGroupsResultSerialization(): void
    {
        $result = new ListGroupsResult([new Group('billing', 'Refunds.')], 'next', 1000, CacheScope::Public);

        $this->assertSame([
            'groups' => [['name' => 'billing', 'description' => 'Refunds.']],
            'nextCursor' => 'next',
            'ttlMs' => 1000,
            'cacheScope' => 'public',
        ], json_decode(json_encode($result, \JSON_THROW_ON_ERROR), true));

        $decoded = ListGroupsResult::fromArray(json_decode(json_encode($result, \JSON_THROW_ON_ERROR), true));
        $this->assertSame('billing', $decoded->groups[0]->name);
        $this->assertSame('next', $decoded->nextCursor);
        $this->assertSame(1000, $decoded->ttlMs);
        $this->assertSame(CacheScope::Public, $decoded->cacheScope);
    }

    #[TestDox('A group result carries its instructions and complete tool definitions, and omits what it does not have')]
    public function testGetGroupResultSerialization(): void
    {
        $tool = new Tool('refund', null, ['type' => 'object'], 'Refund an order.', null);
        $result = new GetGroupResult(instructions: 'Check the order first.', tools: [$tool], ttlMs: 0, cacheScope: CacheScope::Private);

        $data = json_decode(json_encode($result, \JSON_THROW_ON_ERROR), true);

        $this->assertSame('Check the order first.', $data['instructions']);
        $this->assertSame('refund', $data['tools'][0]['name']);
        $this->assertSame(['type' => 'object'], $data['tools'][0]['inputSchema']);
        $this->assertSame(0, $data['ttlMs']);
        $this->assertSame('private', $data['cacheScope']);
        $this->assertArrayNotHasKey('prompts', $data);
        $this->assertArrayNotHasKey('resources', $data);
        $this->assertArrayNotHasKey('groups', $data);

        $decoded = GetGroupResult::fromArray($data);
        $this->assertSame('Check the order first.', $decoded->instructions);
        $this->assertNotNull($decoded->tools);
        $this->assertSame('refund', $decoded->tools[0]->name);
    }

    public function testResultsRejectNegativeTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ListGroupsResult([], ttlMs: -1);
    }
}

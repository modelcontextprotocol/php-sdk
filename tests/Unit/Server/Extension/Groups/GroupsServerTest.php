<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Extension\Groups;

use Mcp\Schema\Enum\CacheScope;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Extension\Groups\Groups;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\RequestMeta;
use Mcp\Server\Builder;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Exception\ConfigurationException;
use Mcp\Server\Server;
use Mcp\Server\Stateless\StatelessProtocol;
use Mcp\Server\Wire\CachePolicy;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

class GroupsServerTest extends TestCase
{
    #[TestDox('addGroup() enables the extension, announced as an empty object')]
    public function testAddGroupEnablesTheExtension(): void
    {
        $answer = self::call(self::builder()->buildStateless(), 'server/discover');

        $extensions = $answer['body']['result']['capabilities']['extensions'];
        $this->assertArrayHasKey(Groups::EXTENSION_ID, $extensions);
        $this->assertSame([], $extensions[Groups::EXTENSION_ID]);
    }

    #[TestDox('Enabling the extension explicitly as well as declaring groups does not enable it twice')]
    public function testExplicitlyEnabledExtensionIsReused(): void
    {
        $answer = self::call(self::builder()->enableExtension(new Groups())->buildStateless(), 'groups/list');

        $this->assertCount(2, $answer['body']['result']['groups']);
    }

    #[TestDox('groups/list returns the declared groups, cursor-paginated, without their contents')]
    public function testListGroupsIsPaginated(): void
    {
        $protocol = self::builder()->setPaginationLimit(1)->buildStateless();

        $first = self::call($protocol, 'groups/list')['body']['result'];
        $this->assertSame([['name' => 'billing', 'title' => 'Billing', 'description' => 'Refunds and invoices.']], $first['groups']);
        $this->assertArrayHasKey('nextCursor', $first);

        $second = self::call($protocol, 'groups/list', ['cursor' => $first['nextCursor']])['body']['result'];
        $this->assertSame([['name' => 'notes', 'description' => 'How to write release notes.']], $second['groups']);
        $this->assertArrayNotHasKey('nextCursor', $second);
    }

    #[TestDox('groups/list refuses a cursor it did not issue')]
    public function testListGroupsRejectsInvalidCursor(): void
    {
        $answer = self::call(self::builder()->buildStateless(), 'groups/list', ['cursor' => 'not-a-cursor']);

        $this->assertSame(Error::INVALID_PARAMS, $answer['body']['error']['code']);
    }

    #[TestDox('groups/list and groups/get carry the caching hints of the configured CachePolicy, private and not cached by default')]
    public function testCacheHints(): void
    {
        $default = self::builder()->buildStateless();
        $this->assertSame(0, self::call($default, 'groups/list')['body']['result']['ttlMs']);
        $this->assertSame('private', self::call($default, 'groups/list')['body']['result']['cacheScope']);
        $this->assertSame(0, self::call($default, 'groups/get', ['name' => 'billing'])['body']['result']['ttlMs']);
        $this->assertSame('private', self::call($default, 'groups/get', ['name' => 'billing'])['body']['result']['cacheScope']);

        $configured = self::builder()
            ->setCachePolicy(CachePolicy::none()
                ->withMethod('groups/list', 60_000, CacheScope::Public)
                ->withMethod('groups/get', 5_000))
            ->buildStateless();

        $list = self::call($configured, 'groups/list')['body']['result'];
        $this->assertSame(60_000, $list['ttlMs']);
        $this->assertSame('public', $list['cacheScope']);

        $group = self::call($configured, 'groups/get', ['name' => 'billing'])['body']['result'];
        $this->assertSame(5_000, $group['ttlMs']);
        $this->assertSame('private', $group['cacheScope']);
    }

    #[TestDox('groups/get returns the instructions and the complete definitions of the scoped tools')]
    public function testGetGroup(): void
    {
        $result = self::call(self::builder()->buildStateless(), 'groups/get', ['name' => 'billing'])['body']['result'];

        $this->assertSame('Look the order up before refunding it.', $result['instructions']);
        $this->assertSame(['refund_order', 'send_invoice'], array_column($result['tools'], 'name'));
        $this->assertSame(['orderId'], $result['tools'][0]['inputSchema']['required']);
        $this->assertArrayNotHasKey('prompts', $result);
    }

    #[TestDox('A group of instructions alone carries no tools member')]
    public function testGetInstructionsOnlyGroup(): void
    {
        $result = self::call(self::builder()->buildStateless(), 'groups/get', ['name' => 'notes'])['body']['result'];

        $this->assertSame('Write in the imperative mood.', $result['instructions']);
        $this->assertArrayNotHasKey('tools', $result);
    }

    #[TestDox('groups/get for an unknown group answers -32002')]
    public function testGetUnknownGroup(): void
    {
        $answer = self::call(self::builder()->buildStateless(), 'groups/get', ['name' => 'nope']);

        $this->assertSame(Error::RESOURCE_NOT_FOUND, $answer['body']['error']['code']);
    }

    #[TestDox('A group whose tools were all unregistered and that has no instructions is gone, from groups/list and groups/get')]
    public function testGroupEmptiedAtRuntimeDisappears(): void
    {
        $registry = new Registry();
        $protocol = Server::builder()
            ->setServerInfo('test-server', '1.0.0')
            ->setRegistry($registry)
            ->addGroup('billing', 'Refunds.')
            ->addTool(static fn (): string => 'ok', 'refund_order', groups: ['billing'])
            ->buildStateless();

        $this->assertCount(1, self::call($protocol, 'groups/list')['body']['result']['groups']);

        $registry->unregisterTool('refund_order');

        $this->assertSame([], self::call($protocol, 'groups/list')['body']['result']['groups']);
        $this->assertSame(Error::RESOURCE_NOT_FOUND, self::call($protocol, 'groups/get', ['name' => 'billing'])['body']['error']['code']);
    }

    #[TestDox('tools/list leaves scoped tools out for a client that negotiated the extension, and pages over what is left')]
    public function testToolsListHidesScopedToolsFromAGroupsClient(): void
    {
        $protocol = self::builder()->setPaginationLimit(1)->buildStateless();

        $first = self::call($protocol, 'tools/list', capabilities: self::groupsClient())['body']['result'];
        $this->assertSame(['lookup_order'], array_column($first['tools'], 'name'));
        $this->assertArrayHasKey('nextCursor', $first);

        $second = self::call($protocol, 'tools/list', ['cursor' => $first['nextCursor']], self::groupsClient())['body']['result'];
        $this->assertSame(['ping'], array_column($second['tools'], 'name'));
        $this->assertArrayNotHasKey('nextCursor', $second);
    }

    #[TestDox('tools/list flattens scoped tools into the list for a client that did not negotiate the extension')]
    public function testToolsListFlattensForOtherClients(): void
    {
        $result = self::call(self::builder()->buildStateless(), 'tools/list')['body']['result'];

        $this->assertSame(['refund_order', 'lookup_order', 'send_invoice', 'ping'], array_column($result['tools'], 'name'));
    }

    #[TestDox('A scoped tool can be called without fetching its group first: discovery gating is not access control')]
    public function testScopedToolIsCallable(): void
    {
        $answer = self::call(
            self::builder()->buildStateless(),
            'tools/call',
            ['name' => 'refund_order', 'arguments' => ['orderId' => '42']],
            self::groupsClient(),
            ['Mcp-Name' => 'refund_order'],
        );

        $this->assertSame('refunded 42', $answer['body']['result']['content'][0]['text']);
    }

    #[TestDox('A group with neither instructions nor tools is refused when the elements load')]
    public function testEmptyGroupIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('"empty"');

        Server::builder()
            ->setServerInfo('test-server', '1.0.0')
            ->setLazyLoading(false)
            ->addGroup('empty', 'Nothing in here.')
            ->buildStateless();
    }

    #[TestDox('A tool scoped to a group that was never declared is refused when the elements load')]
    public function testUndeclaredGroupIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('"billing"');

        Server::builder()
            ->setServerInfo('test-server', '1.0.0')
            ->setLazyLoading(false)
            ->addTool(static fn (): string => 'ok', 'refund_order', groups: ['billing'])
            ->buildStateless();
    }

    #[TestDox('Tool names stay unique across top-level and scoped tools: the later registration of a name replaces the earlier one, placement included')]
    public function testNameIsSharedByTopLevelAndScopedTools(): void
    {
        $protocol = Server::builder()
            ->setServerInfo('test-server', '1.0.0')
            ->addGroup('billing', 'Refunds.')
            ->addTool(static fn (): string => 'scoped', 'refund_order', groups: ['billing'])
            ->addTool(static fn (): string => 'top-level', 'refund_order')
            ->addTool(static fn (): string => 'ok', 'keep_billing_alive', groups: ['billing'])
            ->buildStateless();

        $listed = self::call($protocol, 'tools/list', capabilities: self::groupsClient())['body']['result']['tools'];
        $this->assertSame(['refund_order'], array_column($listed, 'name'));

        $group = self::call($protocol, 'groups/get', ['name' => 'billing'])['body']['result'];
        $this->assertSame(['keep_billing_alive'], array_column($group['tools'], 'name'));
    }

    #[TestDox('#[McpTool(groups: ...)] scopes a discovered tool')]
    public function testDiscoveredToolIsScoped(): void
    {
        $protocol = Server::builder()
            ->setServerInfo('test-server', '1.0.0')
            ->setDiscovery(__DIR__, ['Fixtures'])
            ->addGroup('billing', 'Refunds.')
            ->buildStateless();

        $listed = self::call($protocol, 'tools/list', capabilities: self::groupsClient())['body']['result']['tools'];
        $this->assertSame(['ping'], array_column($listed, 'name'));

        $group = self::call($protocol, 'groups/get', ['name' => 'billing'])['body']['result'];
        $this->assertSame(['refund_order'], array_column($group['tools'], 'name'));
    }

    private static function builder(): Builder
    {
        return Server::builder()
            ->setServerInfo('test-server', '1.0.0')
            ->addGroup('billing', 'Refunds and invoices.', title: 'Billing', instructions: 'Look the order up before refunding it.')
            ->addGroup('notes', 'How to write release notes.', instructions: 'Write in the imperative mood.')
            ->addTool(static fn (string $orderId): string => 'refunded '.$orderId, 'refund_order', groups: ['billing'])
            ->addTool(static fn (string $orderId): string => 'order '.$orderId, 'lookup_order')
            ->addTool(static fn (string $orderId): string => 'sent', 'send_invoice', groups: ['billing'])
            ->addTool(static fn (): string => 'pong', 'ping');
    }

    /**
     * @return array<string, mixed>
     */
    private static function groupsClient(): array
    {
        return ['extensions' => [Groups::EXTENSION_ID => new \stdClass()]];
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, mixed>  $capabilities
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function call(StatelessProtocol $protocol, string $method, array $params = [], array $capabilities = [], array $headers = []): array
    {
        $params['_meta'] = [
            RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
            RequestMeta::CLIENT_CAPABILITIES => json_decode(json_encode((object) $capabilities, \JSON_THROW_ON_ERROR)),
        ];

        $result = $protocol->handle(
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR),
            [
                'MCP-Protocol-Version' => ProtocolVersion::V2026_07_28->value,
                'Mcp-Method' => $method,
                ...$headers,
            ],
        );

        return [
            'status' => $result->httpStatus,
            'body' => json_decode($result->toJson(), true, flags: \JSON_THROW_ON_ERROR),
        ];
    }
}

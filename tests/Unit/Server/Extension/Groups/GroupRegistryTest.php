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

use Mcp\Schema\Extension\Groups\Group;
use Mcp\Server\Exception\InvalidArgumentException;
use Mcp\Server\Exception\LogicException;
use Mcp\Server\Extension\Groups\GroupRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

class GroupRegistryTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validNames(): iterable
    {
        yield 'single character' => ['a'];
        yield 'digits' => ['42'];
        yield 'hyphenated' => ['pull-request-review'];
        yield '64 characters' => [str_repeat('a', 64)];
    }

    #[DataProvider('validNames')]
    public function testAcceptsValidName(string $name): void
    {
        $registry = new GroupRegistry();
        $registry->addGroup(new Group($name, 'A group.'));

        $this->assertTrue($registry->hasGroup($name));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield '65 characters' => [str_repeat('a', 65)];
        yield 'uppercase' => ['Billing'];
        yield 'underscore' => ['pull_request'];
        yield 'leading hyphen' => ['-billing'];
        yield 'trailing hyphen' => ['billing-'];
        yield 'consecutive hyphens' => ['bill--ing'];
        yield 'slash' => ['billing/refunds'];
    }

    #[DataProvider('invalidNames')]
    #[TestDox('A group name is 1-64 lowercase alphanumerics and single inner hyphens')]
    public function testRejectsInvalidName(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new GroupRegistry())->addGroup(new Group($name, 'A group.'));
    }

    public function testRejectsDuplicateGroup(): void
    {
        $registry = new GroupRegistry();
        $registry->addGroup(new Group('billing', 'A group.'));

        $this->expectException(LogicException::class);

        $registry->addGroup(new Group('billing', 'Another group.'));
    }

    public function testKeepsDeclarationOrderAndInstructions(): void
    {
        $registry = new GroupRegistry();
        $registry->addGroup(new Group('billing', 'Refunds.'), 'Check the order first.');
        $registry->addGroup(new Group('admin', 'Users.'));

        $this->assertSame(['billing', 'admin'], array_map(static fn (Group $group): string => $group->name, $registry->getGroups()));
        $this->assertSame('Check the order first.', $registry->getInstructions('billing'));
        $this->assertNull($registry->getInstructions('admin'));
    }

    #[TestDox('A tool may be scoped to several groups, and scoping it again replaces its groups')]
    public function testScopesTools(): void
    {
        $registry = new GroupRegistry();
        $registry->addGroup(new Group('billing', 'Refunds.'));
        $registry->addGroup(new Group('support', 'Tickets.'));

        $registry->scopeTool('refund', ['billing', 'support']);
        $registry->scopeTool('invoice', ['billing']);

        $this->assertTrue($registry->isScopedTool('refund'));
        $this->assertFalse($registry->isScopedTool('ping'));
        $this->assertSame(['billing', 'support'], $registry->getToolGroups('refund'));
        $this->assertSame(['billing'], $registry->getToolGroups('invoice'));
        $this->assertSame([], $registry->getToolGroups('ping'));

        $registry->scopeTool('refund', ['support']);
        $this->assertSame(['support'], $registry->getToolGroups('refund'));

        $registry->scopeTool('refund', []);
        $this->assertFalse($registry->isScopedTool('refund'));
    }

    public function testRejectsToolScopedToUndeclaredGroup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"nope"');

        (new GroupRegistry())->scopeTool('refund', ['nope']);
    }
}

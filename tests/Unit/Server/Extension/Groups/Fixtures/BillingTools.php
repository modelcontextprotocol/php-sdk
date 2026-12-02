<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Extension\Groups\Fixtures;

use Mcp\Server\Capability\Attribute\McpTool;

final class BillingTools
{
    #[McpTool(name: 'refund_order', description: 'Refund an order.', groups: ['billing'])]
    public function refund(string $orderId): string
    {
        return 'refunded '.$orderId;
    }

    #[McpTool(name: 'ping', description: 'Check the server is up.')]
    public function ping(): string
    {
        return 'pong';
    }
}

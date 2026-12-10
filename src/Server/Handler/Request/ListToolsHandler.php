<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Handler\Request;

use Mcp\Schema\Extension\Groups\Groups;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Registry\CursorPaginator;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\InvalidCursorException;
use Mcp\Server\Extension\Groups\GroupRegistry;
use Mcp\Server\Session\SessionInterface;

/**
 * @implements RequestHandlerInterface<ListToolsResult>
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
final class ListToolsHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly RegistryInterface $registry,
        private readonly int $pageSize = 20,
        private readonly ?GroupRegistry $groups = null,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request instanceof ListToolsRequest;
    }

    /**
     * @return Response<ListToolsResult>
     *
     * @throws InvalidCursorException When the cursor is invalid
     */
    public function handle(Request $request, SessionInterface $session): Response
    {
        \assert($request instanceof ListToolsRequest);

        if (null === $this->groups || !(new ClientGateway($session))->supportsExtension(Groups::EXTENSION_ID)) {
            $page = $this->registry->getTools($this->pageSize, $request->cursor);

            return new Response(
                $request->getId(),
                new ListToolsResult($page->references, $page->nextCursor),
            );
        }

        // Scoped tools are left out for a client that fetches them with groups/get,
        // and listed for any other one, decided on every request (statelessness).
        // Placement is known once the registry has loaded, so it is read after.
        $topLevel = array_filter(
            $this->registry->getTools()->references,
            fn (Tool $tool): bool => !$this->groups->isScopedTool($tool->name),
        );
        [$tools, $nextCursor] = CursorPaginator::paginate($topLevel, $this->pageSize, $request->cursor);

        return new Response($request->getId(), new ListToolsResult($tools, $nextCursor));
    }
}

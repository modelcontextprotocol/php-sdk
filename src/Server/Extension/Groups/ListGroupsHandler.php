<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Extension\Groups;

use Mcp\Schema\Extension\Groups\Group;
use Mcp\Schema\Extension\Groups\ListGroupsRequest;
use Mcp\Schema\Extension\Groups\ListGroupsResult;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Server\Capability\Registry\CursorPaginator;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\InvalidCursorException;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Wire\CachePolicy;

/**
 * Answers `groups/list` with the groups that have something to return.
 *
 * @implements RequestHandlerInterface<ListGroupsResult>
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class ListGroupsHandler implements RequestHandlerInterface
{
    private readonly CachePolicy $cachePolicy;

    public function __construct(
        private readonly GroupRegistry $groups,
        private readonly RegistryInterface $registry,
        private readonly int $pageSize = 20,
        ?CachePolicy $cachePolicy = null,
    ) {
        $this->cachePolicy = $cachePolicy ?? CachePolicy::none();
    }

    public function supports(Request $request): bool
    {
        return $request instanceof ListGroupsRequest;
    }

    /**
     * @return Response<ListGroupsResult>
     *
     * @throws InvalidCursorException When the cursor is invalid
     */
    public function handle(Request $request, SessionInterface $session): Response
    {
        \assert($request instanceof ListGroupsRequest);

        $resolvedTools = $this->groups->resolveTools($this->registry);
        $groups = array_filter(
            $this->groups->getGroups(),
            fn (Group $group): bool => $this->groups->hasContents($group->name, $resolvedTools),
        );

        [$page, $nextCursor] = CursorPaginator::paginate($groups, $this->pageSize, $request->cursor);
        $method = ListGroupsRequest::getMethod();

        return new Response(
            $request->getId(),
            new ListGroupsResult($page, $nextCursor, $this->cachePolicy->ttlFor($method), $this->cachePolicy->scopeFor($method)),
        );
    }
}

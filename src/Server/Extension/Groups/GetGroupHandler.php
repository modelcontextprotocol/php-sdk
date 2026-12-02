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

use Mcp\Schema\Extension\Groups\GetGroupRequest;
use Mcp\Schema\Extension\Groups\GetGroupResult;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Wire\CachePolicy;

/**
 * Answers `groups/get` with the group's instructions and the complete
 * definitions of its scoped tools. Fetching records nothing: activating a
 * group is the client's business.
 *
 * @implements RequestHandlerInterface<GetGroupResult>
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class GetGroupHandler implements RequestHandlerInterface
{
    private readonly CachePolicy $cachePolicy;

    public function __construct(
        private readonly GroupRegistry $groups,
        private readonly RegistryInterface $registry,
        ?CachePolicy $cachePolicy = null,
    ) {
        $this->cachePolicy = $cachePolicy ?? CachePolicy::none();
    }

    public function supports(Request $request): bool
    {
        return $request instanceof GetGroupRequest;
    }

    /**
     * @return Response<GetGroupResult>|Error
     */
    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        \assert($request instanceof GetGroupRequest);

        $resolvedTools = $this->groups->resolveTools($this->registry);

        if (!$this->groups->hasGroup($request->name) || !$this->groups->hasContents($request->name, $resolvedTools)) {
            return Error::forResourceNotFound(\sprintf('Group "%s" not found.', $request->name), $request->getId());
        }

        $method = GetGroupRequest::getMethod();

        return new Response($request->getId(), new GetGroupResult(
            instructions: $this->groups->getInstructions($request->name),
            tools: $resolvedTools[$request->name] ?? null,
            ttlMs: $this->cachePolicy->ttlFor($method),
            cacheScope: $this->cachePolicy->scopeFor($method),
        ));
    }
}

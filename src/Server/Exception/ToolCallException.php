<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Exception;

use Mcp\Schema\Enum\StructuredContent;

/**
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
final class ToolCallException extends RuntimeException
{
    public readonly mixed $structuredContent;

    private readonly bool $structuredContentPresent;

    /**
     * @param mixed $structuredContent Machine-readable details of the failure, sent as the `structuredContent` of the
     *                                 error result. Omit it or pass {@see StructuredContent::Absent} to leave the field out.
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        mixed $structuredContent = StructuredContent::Absent,
    ) {
        parent::__construct($message, $code, $previous);

        $this->structuredContentPresent = StructuredContent::Absent !== $structuredContent;
        $this->structuredContent = $this->structuredContentPresent ? $structuredContent : null;
    }

    public function hasStructuredContent(): bool
    {
        return $this->structuredContentPresent;
    }
}

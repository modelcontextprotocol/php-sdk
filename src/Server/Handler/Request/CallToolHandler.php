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

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\StructuredContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\InputRequiredResult;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Mcp\Server\Exception\RegistryException;
use Mcp\Server\Exception\SessionRequiredException;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Exception\ToolNotFoundException;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A tools/call answers with the tool's output or, under MRTR, with a request
 * for the input it still needs.
 *
 * @implements RequestHandlerInterface<CallToolResult|InputRequiredResult>
 *
 * @author Christopher Hertel <mail@christopher-hertel.de>
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
final class CallToolHandler implements RequestHandlerInterface
{
    private SchemaValidator $schemaValidator;

    public function __construct(
        private readonly RegistryInterface $registry,
        private readonly ReferenceHandlerInterface $referenceHandler,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?SchemaValidator $schemaValidator = null,
    ) {
        $this->schemaValidator = $schemaValidator ?? new SchemaValidator(logger: $logger);
    }

    public function supports(Request $request): bool
    {
        return $request instanceof CallToolRequest;
    }

    /**
     * @return Response<CallToolResult|InputRequiredResult>|Error
     */
    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        \assert($request instanceof CallToolRequest);

        $toolName = $request->name;
        $arguments = $request->arguments;

        $this->logger->info('Calling tool', ['name' => $toolName]);

        try {
            $reference = $this->registry->getTool($toolName);
        } catch (ToolNotFoundException $e) {
            $this->logger->error('Tool not found', ['name' => $toolName, 'exception' => $e]);

            // -32601 answers an unknown *method*; tools/call exists, it is the
            // name in its params that does not.
            return Error::forInvalidParams($e->getMessage(), $request->getId());
        }

        $context = new RequestContext($session, $request);

        $inputSchema = $reference->tool->inputSchema;
        $validationErrors = $this->schemaValidator->validateAgainstJsonSchema((object) $arguments, $inputSchema);
        if (!empty($validationErrors)) {
            $summaryMessage = "Invalid parameters for tool '{$toolName}': ".self::summarizeValidationErrors($validationErrors);

            $this->logger->debug('Tool arguments do not match the input schema', [
                'name' => $toolName,
                'validation_errors' => $validationErrors,
            ]);

            if ($context->getProtocolVersion()->reportsInvalidToolArgumentsAsToolError()) {
                return new Response($request->getId(), CallToolResult::error([new TextContent($summaryMessage)]));
            }

            return Error::forInvalidParams($summaryMessage, $request->getId(), ['validation_errors' => $validationErrors]);
        }

        $this->logger->debug('Executing tool', ['name' => $toolName, 'arguments' => $arguments]);

        $arguments['_session'] = $session;
        $arguments['_request'] = $request;

        try {
            $result = $this->referenceHandler->handle($reference, $arguments);

            // An ask is a result in its own right, not tool output.
            if ($result instanceof InputRequiredResult) {
                return new Response($request->getId(), $result);
            }

            $protocolVersion = $context->getProtocolVersion();

            $structuredContent = null;
            if (!$result instanceof CallToolResult) {
                $structuredContent = $reference->extractStructuredContent($result, $protocolVersion);

                if (StructuredContent::Absent === $structuredContent && null !== $reference->tool->outputSchema) {
                    $this->logger->warning('Tool declares an "outputSchema" but returned a value that cannot be sent as "structuredContent"; the value is only carried in "content".', [
                        'name' => $toolName,
                        'result_type' => get_debug_type($result),
                    ]);
                }

                // SEP-2106: a primitive `structuredContent` needs its serialized JSON in `content`.
                $content = null === $structuredContent || \is_scalar($structuredContent)
                    ? [new TextContent(json_encode($structuredContent, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE))]
                    : $reference->formatResult($result);
                $result = new CallToolResult($content, structuredContent: $structuredContent);
            } elseif ($protocolVersion->requiresObjectStructuredContent()
                && $result->hasStructuredContent()
                && !self::isJsonObject($result->structuredContent)
            ) {
                // A tool building its own `CallToolResult` bypasses the extraction
                // rules on purpose, so the value is sent as it was set — but before
                // SEP-2106 only a JSON object is valid here, whether the value is a
                // list or a scalar, and clients may reject it.
                $this->logger->warning('Tool returned a "CallToolResult" whose "structuredContent" is not a JSON object, which the negotiated protocol revision requires; sending it unchanged.', [
                    'name' => $toolName,
                    'protocol_version' => $protocolVersion->value,
                    'structured_content_type' => get_debug_type($result->structuredContent),
                ]);
            }

            $this->logger->debug('Tool executed successfully', [
                'name' => $toolName,
                'result_type' => \gettype($result),
                'structured_content' => StructuredContent::Absent === $structuredContent ? null : $structuredContent,
            ]);

            return new Response($request->getId(), $this->validateStructuredContent($reference->tool, $result) ?? $result);
        } catch (MissingRequiredClientCapabilityException $e) {
            // Not a tool failure — the request was unservable, and the client
            // needs to retry declaring the capability. Rendered as -32021.
            throw $e;
        } catch (SessionRequiredException $e) {
            throw $e;
        } catch (ToolCallException $e) {
            $this->logger->debug(\sprintf('Error while executing tool "%s": "%s".', $toolName, $e->getMessage()), [
                'tool' => $toolName,
                'arguments' => $arguments,
                'exception' => $e,
            ]);

            $errorContent = [new TextContent($e->getMessage())];

            return new Response($request->getId(), CallToolResult::error($errorContent));
        } catch (\Throwable $e) {
            if ($e instanceof RegistryException && $e->isInvalidParams()) {
                $this->logger->warning('Invalid arguments for tool', ['name' => $toolName, 'exception' => $e]);

                if ($context->getProtocolVersion()->reportsInvalidToolArgumentsAsToolError()) {
                    return new Response($request->getId(), CallToolResult::error([new TextContent($e->getMessage())]));
                }

                return Error::forInvalidParams($e->getMessage(), $request->getId());
            }

            $this->logger->error('Unhandled error during tool execution', [
                'name' => $toolName,
                'exception' => $e,
            ]);

            return Error::forInternalError('Error while executing tool', $request->getId());
        }
    }

    /**
     * A tool declaring an `outputSchema` promises every `structuredContent` it sends
     * conforms to it, in every revision. A mismatch is the server's own bug, but it
     * is reported as a tool execution error rather than a protocol error so that the
     * model sees what went wrong.
     *
     * @return CallToolResult|null the error result to send instead, or null when there is nothing to report
     */
    private function validateStructuredContent(Tool $tool, CallToolResult $result): ?CallToolResult
    {
        // Error results carry a failure message rather than the declared output.
        if (null === $tool->outputSchema || $result->isError || !$result->hasStructuredContent()) {
            return null;
        }

        // Validate the value as it is sent, incl. `JsonSerializable` and `{}` vs. `[]`.
        $sent = json_decode(json_encode($result->structuredContent, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);

        $validationErrors = $this->schemaValidator->validateAgainstJsonSchema($sent, $tool->outputSchema);
        if ([] === $validationErrors) {
            return null;
        }

        $summaryMessage = "Invalid structured output for tool '{$tool->name}': ".self::summarizeValidationErrors($validationErrors);

        $this->logger->error($summaryMessage, [
            'name' => $tool->name,
            'validation_errors' => $validationErrors,
        ]);

        return CallToolResult::error([new TextContent($summaryMessage)]);
    }

    /**
     * @param list<array{pointer: string, keyword: string, message: string}> $validationErrors
     */
    private static function summarizeValidationErrors(array $validationErrors): string
    {
        $errorMessages = [];

        foreach ($validationErrors as $errorDetail) {
            $pointer = $errorDetail['pointer'] ?? '';
            $message = $errorDetail['message'] ?? 'Unknown validation error';
            $errorMessages[] = ('/' !== $pointer && '' !== $pointer ? "Property '{$pointer}': " : '').$message;
        }

        $summary = implode('; ', \array_slice($errorMessages, 0, 3));
        if (\count($errorMessages) > 3) {
            $summary .= '; ...and more errors.';
        }

        return $summary;
    }

    /**
     * Whether a `structuredContent` value encodes as a JSON object — the only shape
     * revisions predating SEP-2106 accept.
     */
    private static function isJsonObject(mixed $value): bool
    {
        return $value instanceof \stdClass || (\is_array($value) && !array_is_list($value));
    }
}

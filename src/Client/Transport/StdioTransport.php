<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Client\Transport;

use Mcp\Client\Exception\ConnectionException;
use Mcp\Client\Exception\InvalidArgumentException;
use Mcp\Client\Exception\RequestCancelledException;
use Mcp\Client\Exception\TimeoutException;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use Psr\Log\LoggerInterface;

/**
 * Client transport that spawns a child process and communicates via stdio.
 *
 * This transport handles all blocking operations:
 * - Spawning the server process
 * - Reading from stdout in a polling loop
 * - Writing to stdin
 * - Managing Fibers waiting for responses
 *
 * @phpstan-import-type McpFiber from TransportInterface
 * @phpstan-import-type FiberSuspend from TransportInterface
 *
 * @author Kyrian Obikwelu <koshnawaza@gmail.com>
 */
class StdioTransport extends BaseTransport
{
    /** @var resource|null */
    private $process;

    /** @var resource|null */
    private $stdin;

    /** @var resource|null */
    private $stdout;

    /** @var resource|null */
    private $stderr;

    private string $inputBuffer = '';

    private string $stderrBuffer = '';

    /**
     * Why the server's output ended, kept because every later tick sees the end of output
     * again and would wait out the exit grace each time, and because before PHP 8.3
     * proc_get_status() reports the exit code only on its first call after the exit.
     */
    private ?string $exitReason = null;

    /**
     * Default cap on the bytes buffered while waiting for a complete line.
     */
    public const DEFAULT_MAX_BUFFER_SIZE = 4 * 1024 * 1024;

    /**
     * Bytes of the most recent stderr kept to explain why the server stopped.
     */
    public const MAX_STDERR_BUFFER_SIZE = 8 * 1024;

    /**
     * How long a server that closed its output is given to exit, so its exit code can be reported.
     */
    private const EXIT_GRACE_SECONDS = 0.1;

    /**
     * Bytes of stderr read in one go at most: a pipe's usual capacity, so what an exited server left behind is read whole.
     */
    private const MAX_STDERR_READ = 64 * 1024;

    /** @var McpFiber|null */
    private ?\Fiber $activeFiber = null;

    /** @var FiberSuspend|null */
    private ?array $activeSuspend = null;

    /**
     * @param string                     $command       The command to run
     * @param array<int, string>         $args          Command arguments
     * @param string|null                $cwd           Working directory
     * @param array<string, string>|null $env           Environment variables
     * @param int                        $maxBufferSize Maximum bytes buffered while waiting for a complete line. The
     *                                                  buffer is only drained on a "\n"; a spawned server that streams
     *                                                  stdout without ever emitting a newline would otherwise grow it
     *                                                  without bound and exhaust client memory. Reaching the cap aborts
     *                                                  the read instead. Raise it for servers that emit single frames
     *                                                  larger than the default.
     */
    public function __construct(
        private readonly string $command,
        private readonly array $args = [],
        private readonly ?string $cwd = null,
        private readonly ?array $env = null,
        ?LoggerInterface $logger = null,
        private readonly int $maxBufferSize = self::DEFAULT_MAX_BUFFER_SIZE,
    ) {
        parent::__construct($logger);

        if ($maxBufferSize < 1) {
            throw new InvalidArgumentException(\sprintf('The maximum buffer size must be a positive number of bytes, got %d.', $maxBufferSize));
        }
    }

    public function connect(): void
    {
        $this->spawnProcess();

        $fiber = new \Fiber(fn () => $this->handleInitialize());
        $this->activeFiber = $fiber;

        $fiber->start();

        while (!$fiber->isTerminated()) {
            $this->tick();
        }

        $result = $fiber->getReturn();
        $this->activeFiber = null;

        if ($result instanceof Error) {
            $this->close();
            throw new ConnectionException('Initialization failed: '.$result->message);
        }

        $this->logger->info('Client connected and initialized');
    }

    public function send(string $data): void
    {
        if (null === $this->stdin || !\is_resource($this->stdin)) {
            throw new ConnectionException('Process stdin not available');
        }

        if (false === @fwrite($this->stdin, $data."\n")) {
            $this->state?->setInitialized(false);

            throw new ConnectionException('Could not write to the server process; it is no longer running.');
        }

        fflush($this->stdin);

        $this->logger->debug('Sent message to server', ['data' => $data]);
    }

    /**
     * @param McpFiber                                                                $fiber
     * @param (callable(float $progress, ?float $total, ?string $message): void)|null $onProgress
     */
    public function runRequest(\Fiber $fiber, ?callable $onProgress = null): Response|Error
    {
        $this->activeFiber = $fiber;
        try {
            $this->activeSuspend = $fiber->start();

            while (!$fiber->isTerminated()) {
                $this->tick();
            }

            return $fiber->getReturn();
        } finally {
            $this->activeFiber = null;
            $this->activeSuspend = null;
        }
    }

    public function close(): void
    {
        if (\is_resource($this->stdin)) {
            fclose($this->stdin);
            $this->stdin = null;
        }
        if (\is_resource($this->stdout)) {
            fclose($this->stdout);
            $this->stdout = null;
        }
        if (\is_resource($this->stderr)) {
            fclose($this->stderr);
            $this->stderr = null;
        }
        if (\is_resource($this->process)) {
            proc_terminate($this->process, 15); // SIGTERM
            proc_close($this->process);
            $this->process = null;
        }

        $this->handleClose('Transport closed');
    }

    private function spawnProcess(): void
    {
        // A transport may be respawned on a retry, so clear anything the
        // previous process left behind.
        $this->inputBuffer = '';
        $this->stderrBuffer = '';
        $this->exitReason = null;

        $descriptors = [
            0 => ['pipe', 'r'], // stdin
            1 => ['pipe', 'w'], // stdout
            2 => ['pipe', 'w'], // stderr
        ];

        $cmd = escapeshellcmd($this->command);
        foreach ($this->args as $arg) {
            $cmd .= ' '.escapeshellarg($arg);
        }

        $process = proc_open(
            // cmd.exe cannot pass every argument on, and escapeshellarg() blanks what it cannot quote.
            'Windows' === \PHP_OS_FAMILY ? [$this->command, ...$this->args] : $cmd,
            $descriptors,
            $pipes,
            $this->cwd,
            $this->env
        );

        if (!\is_resource($process)) {
            throw new ConnectionException('Failed to start process: '.$cmd);
        }

        $this->process = $process;

        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];

        // Set non-blocking mode for reading
        stream_set_blocking($this->stdout, false);
        stream_set_blocking($this->stderr, false);

        $this->logger->info('Started MCP server process', ['command' => $cmd]);
    }

    private function tick(): void
    {
        $this->processInput();
        $this->processFiber();
        $this->processStderr();

        usleep(1000); // 1ms
    }

    private function processInput(): void
    {
        if (null === $this->stdout || !\is_resource($this->stdout)) {
            return;
        }

        if (!$this->hasInput($this->stdout)) {
            return;
        }

        $data = fread($this->stdout, 8192);
        if (false !== $data && '' !== $data) {
            $this->inputBuffer .= $data;
        }

        while (false !== ($pos = strpos($this->inputBuffer, "\n"))) {
            if ($pos > $this->maxBufferSize) {
                $this->abortInput(\sprintf('a line of %d bytes exceeds the %d byte limit', $pos, $this->maxBufferSize));

                return;
            }

            $line = substr($this->inputBuffer, 0, $pos);
            $this->inputBuffer = substr($this->inputBuffer, $pos + 1);

            $trimmed = trim($line);
            if (!empty($trimmed)) {
                $this->handleMessage($trimmed);
            }
        }

        if (\strlen($this->inputBuffer) > $this->maxBufferSize) {
            $this->abortInput(\sprintf('buffered %d bytes without a newline, exceeding the %d byte limit', \strlen($this->inputBuffer), $this->maxBufferSize));

            return;
        }

        // Only on an empty read, so an answer arriving with the end of output is taken first.
        if (('' === $data || false === $data) && \is_resource($this->stdout) && feof($this->stdout)) {
            // The client has to connect again before its next call.
            $this->state?->setInitialized(false);
            $this->failPending($this->exitReason(), [self::CONNECTION_LOST => true]);
        }
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function failPending(string $reason, ?array $data = null): void
    {
        if (null === $this->state) {
            return;
        }

        foreach ($this->state->getPendingRequests() as $pending) {
            $requestId = $pending['request_id'];
            $this->state->storeResponse($requestId, (new Error($requestId, Error::INTERNAL_ERROR, $reason, $data))->jsonSerialize());
        }
    }

    /**
     * Discard the input buffer and fail any in-flight request.
     *
     * The waiting fiber is resolved with an error immediately so the caller
     * fails fast, rather than spinning until the request timeout elapses.
     */
    private function abortInput(string $reason): void
    {
        $bufferedBytes = \strlen($this->inputBuffer);
        $this->inputBuffer = '';

        $this->logger->warning('Aborting stdio input: '.$reason, [
            'buffered_bytes' => $bufferedBytes,
            'max_buffer_size' => $this->maxBufferSize,
        ]);

        $this->failPending('stdio input aborted: '.$reason);
    }

    private function processFiber(): void
    {
        if (null === $this->activeFiber || !$this->activeFiber->isSuspended()) {
            return;
        }

        if (null === $this->state) {
            return;
        }

        $pendingRequests = $this->state->getPendingRequests();

        foreach ($pendingRequests as $pending) {
            $requestId = $pending['request_id'];
            $timestamp = $pending['timestamp'];
            $timeout = $pending['timeout'];

            // Check if response arrived
            $response = $this->state->consumeResponse($requestId);

            if (null !== $response) {
                $this->logger->debug('Resuming fiber with response', ['request_id' => $requestId]);
                $this->activeSuspend = $this->activeFiber->resume($response);

                return;
            }

            if (($this->activeSuspend['request_id'] ?? null) === $requestId) {
                if (($this->activeSuspend['cancellation'] ?? null)?->isCancellationRequested()) {
                    $this->activeFiber->throw(new RequestCancelledException('The client cancelled the request.'));

                    return;
                }

                $deadline = $this->activeSuspend['deadline'] ?? null;
                if (null !== $deadline) {
                    if (microtime(true) >= $deadline) {
                        $this->activeFiber->throw(new TimeoutException('The request deadline expired.'));
                    }

                    return;
                }
            }

            // Check timeout
            if (microtime(true) - $timestamp >= $timeout) {
                $this->logger->warning('Request timed out', ['request_id' => $requestId]);
                $error = Error::forInternalError('Request timed out', $requestId);
                $this->activeSuspend = $this->activeFiber->resume($error);

                return;
            }
        }
    }

    /**
     * @param resource $stream
     */
    private function hasInput($stream): bool
    {
        $read = [$stream];
        $write = $except = null;

        // fread() on an idle Windows pipe blocks even in non-blocking mode; a stream that cannot be selected is just read.
        try {
            return 0 !== @stream_select($read, $write, $except, 0);
        } catch (\ValueError) {
            return true;
        }
    }

    /**
     * Read what the server wrote to stderr, keeping its tail to explain a later failure.
     */
    private function processStderr(): void
    {
        if (null === $this->stderr || !\is_resource($this->stderr)) {
            return;
        }

        // A server that never stops writing to stderr must not keep the loop
        // from reading its answers and enforcing timeouts.
        $read = 0;
        while ($read < self::MAX_STDERR_READ && $this->hasInput($this->stderr) && false !== ($chunk = fread($this->stderr, 8192)) && '' !== $chunk) {
            $read += \strlen($chunk);
            $this->logger->debug('Server stderr', ['output' => trim($chunk)]);

            $this->stderrBuffer = substr($this->stderrBuffer.$chunk, -self::MAX_STDERR_BUFFER_SIZE);
        }
    }

    /**
     * Why the server's output ended: how the process exited, if it did, and the end of its stderr.
     */
    private function exitReason(): string
    {
        if (null !== $this->exitReason) {
            return $this->exitReason;
        }

        $ending = $this->awaitExit();
        $this->processStderr();

        $reason = null !== $ending
            ? 'The server process '.$ending
            : 'The server process closed its output';

        $stderr = trim($this->stderrBuffer);

        return $this->exitReason = '' !== $stderr ? $reason.': '.$stderr : $reason.'.';
    }

    /**
     * Give a server that closed its output a moment to exit, which it usually does next.
     *
     * @return string|null how the process ended, or null if it is still running
     */
    private function awaitExit(): ?string
    {
        if (!\is_resource($this->process)) {
            return null;
        }

        $deadline = microtime(true) + self::EXIT_GRACE_SECONDS;

        do {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                // A process ended by a signal has no exit code; PHP reports -1 for it.
                if ($status['signaled']) {
                    return \sprintf('was killed by signal %d', $status['termsig']);
                }

                return $status['exitcode'] >= 0 ? \sprintf('exited with code %d', $status['exitcode']) : 'exited';
            }

            usleep(1000);
        } while (microtime(true) < $deadline);

        return null;
    }
}
